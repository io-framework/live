<?php

namespace Io\Live;

use Closure;
use InvalidArgumentException;
use LogicException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionObject;
use Throwable;
use WeakMap;
use Io\Attributes\Inject;
use Io\Html;
use Io\Http\{Request, UploadedFile};
use Io\Support\FiberLocal;

/**
 * @internal One browser tab's components on the server, for as long as its WebSocket is open. Messages from the browser
 * (JSON): `{"t":"mount","id":"c0","c":"app-add-to-cart","p":{...}}` creates a top-level component with its inputs,
 * `{"t":"call","id":"c0.1","m":"add","a":[...]}` calls a method its template wires up, on a top-level
 * component or a child; `"m":"remove~3f0c…"` one the template bound to arguments (`data-on-click="remove($line->product)"`). After a change every top-level component renders; the changed ones go back as `{"id","html"}`;
 * a failure as `{"id","error":true}` without details. The circuit keeps running either way. Actions, timers and
 * broadcasts run one at a time per tab, even when one of them waits on I/O: a render never sends older HTML last.
 */
final class Circuit
{
    // ponytail: fixed limit per call; every file costs its content plus an object, an option once a form needs more
    private const MAX_FILES = 20;

    // ponytail: fixed; what a browser may send ahead of a tab that is still busy, an option once one needs more
    private const MAX_QUEUED = 200;

    /** @var array<string, Node> Every component by ID, children included. */
    private array $nodes = [];

    /** @var array<string, array<string, mixed>> node id => the query values last sent for it */
    private array $queries = [];

    private int $roots = 0;

    /** @var list<Closure(): void> What waits for its turn on this tab, oldest first */
    private array $queue = [];

    private bool $working = false;

    /** @var list<string>|null The topics of the broadcast that waits for its turn, none for every component; null when none waits */
    private ?array $waitingTopics = null;

    /** @var Closure(float, Closure(): void): (Closure(): void) */
    private Closure $every;

    /** This tab's #[Scoped] services; shared by all its components. */
    private Scope $services;

    private Connection $connection;

    private Js $js;

    private Broadcast $broadcast;

    /** @var Closure(): void */
    private Closure $close;

    /** @var Closure(): void Sets the FiberLocal values of the connection's request (the locale, the request itself) again */
    private Closure $context;

    /** @var WeakMap<object, int> Objects bound to calls, numbered in the order they first were */
    private WeakMap $objects;

    private int $nextObject = 0;

    /** What the circuit is doing, for the developer's details of an error: `mount`, `call "add"`, `#[Every] tick` */
    private string $cause = '';

    // ponytail: fixed thresholds of the dev warnings, options once someone needs others
    private const SLOW_MS = 50.0;
    private const BIG_BYTES = 100_000;
    private const MANY_COMPONENTS = 30;
    private const TIMER_MESSAGES_PER_SECOND = 10;

    /** In dev: when the work behind the next trace started, hrtime in ns */
    private int $started = 0;

    /** @var list<array{string, string, float, ?int}> In dev: the renders since the last trace: id, selector, ms, bytes sent or null */
    private array $renders = [];

    /** @var list<float> In dev: when timers sent something in the last second */
    private array $ticks = [];

    /** @var array<string, array<array-key, mixed>> In dev: state to put back into the components with these IDs, after PHP reloaded */
    private array $restore = [];

    /** @var array<class-string, ReflectionMethod|null> Each component class's #[Topics] method, once looked up */
    private static array $topicsMethods = [];

    /**
     * @param Closure(string): void $send Writes one message to the browser.
     * @param Closure(Throwable): void $report Logs a failure.
     * @param (Closure(float, Closure(): void): (Closure(): void))|null $every Starts a timer and returns its cancel; Tenma's setInterval by default.
     * @param Request|null $request The request the connection came in with; components reach it through Connection.
     * @param (Closure(): void)|null $close Closes the connection, so that the browser connects again
     * @param string|null $page The page the browser is on, as it reported it; null for $request's own
     * @param bool $connected Whether a browser is on the other end; a page's first render has none, and no broadcast to hear
     */
    public function __construct(
        private LivePlugin $live,
        private Closure $send,
        private Closure $report,
        ?Closure $every = null,
        ?Request $request = null,
        ?Closure $close = null,
        ?string $page = null,
        bool $connected = true,
    ) {
        $this->close = $close ?? static fn () => null;
        $this->context = FiberLocal::capture();
        $this->services = $live->scope();
        $this->objects = new WeakMap();
        $this->connection = new Connection(
            $request ?? Request::fromParts('GET', '/'),
            $page,
            fn () => $this->changed(cause: 'Connection::render()'),
        );
        $this->services->put($this->connection);
        $this->js = new Js(fn (string $message) => ($this->send)($message), fn (): bool => $this->working);
        $this->services->put($this->js);
        $this->every = $every ?? static fn (float $seconds, Closure $work): Closure => \Threading\Timer::every($seconds, $work)->cancel(...);
        $this->broadcast = $this->services->get(Broadcast::class);
        if ($connected) {
            $this->broadcast->connect($this);
        }
    }

    /**
     * The page's render of a top-level component, children included, before any circuit exists. The children's
     * IDs are relative (".0"): the browser puts the top-level ID it picks in front.
     *
     * @param array<string, mixed> $inputs
     * @param string $attributes Further attributes for the tag, already escaped: ' class="big"'
     * @param Request|null $request The page's request, for components that read it through Connection
     */
    public static function page(LivePlugin $live, string $selector, array $inputs, string $attributes = '', ?Request $request = null): string
    {
        // The inputs go into the page and come back from the browser when it connects: only what survives JSON
        foreach ($inputs as $name => $value) {
            if (!self::plain($value)) {
                throw new InvalidArgumentException("<$selector> input '$name': a page passes numbers, strings, booleans, null and arrays of them, not " . get_debug_type($value) . '. The browser sends them back on connect; pass an ID and let the component load the object');
            }
        }
        if ($request !== null) {
            $inputs += $live->queryInputs($selector, $request);
        }
        $none = static fn () => null;
        $circuit = new self($live, $none, $none, static fn (): Closure => $none, $request, connected: false);
        $circuit->js->connected(false);
        [$component, $template] = $live->create($selector, $inputs, $circuit->services);
        $html = $circuit->html($circuit->node('', $selector, $component, $template, null));
        if ($circuit->connection->takeNavigation() !== null) {
            throw new LogicException("<$selector> called navigate() while the page renders: only actions and timers can");
        }
        return sprintf(
            '<%1$s%4$s data-live data-inputs="%2$s">%3$s</%1$s>',
            $selector,
            htmlspecialchars(json_encode((object) $inputs, JSON_THROW_ON_ERROR), ENT_QUOTES),
            $html,
            $attributes,
        );
    }

    public function handle(string $message): void
    {
        // The browser's answer to an action that waits for it: that action holds the tab until it arrives
        if (self::isAnswer($message)) {
            $this->within(fn () => $this->receive($message));
            return;
        }
        if (count($this->queue) >= self::MAX_QUEUED) {
            $this->live->notice('a browser sent more than a busy tab can hold: its connection is closed');
            ($this->close)();
            return;
        }
        $this->serial(fn () => $this->receive($message));
    }

    /**
     * Runs $work once everything before it on this tab is done: timers, broadcasts and the browser's messages run
     * in fibers of their own, and a render that waits on a query must not send its HTML after a newer one. Whoever
     * finds the tab free works through what arrived meanwhile, the others return at once.
     */
    private function serial(Closure $work): void
    {
        $this->queue[] = $work;
        if ($this->working) {
            return;
        }
        $this->working = true;
        try {
            while (($next = array_shift($this->queue)) !== null) {
                try {
                    $this->within($next);
                } catch (Throwable $e) {
                    ($this->report)($e);
                }
            }
        } finally {
            $this->working = false;
        }
    }

    /**
     * Runs $work with the FiberLocal values the connection's request had, wherever it runs: in a timer or in the
     * request that sent a broadcast. The values of the code around it are set again afterwards.
     */
    private function within(Closure $work): void
    {
        $around = FiberLocal::capture();
        ($this->context)();
        try {
            $work();
        } finally {
            $around();
        }
    }

    private function receive(string $message): void
    {
        $msg = json_decode($message, true);
        // The browser wrote changed #[Input(query: ...)] properties into its address: {"t":"page","page":"/s?q=x"}
        if (is_array($msg) && ($msg['t'] ?? null) === 'page') {
            $this->connection->moved($msg['page'] ?? null);
            return;
        }
        // What a function of Js::invoke() returned: {"t":"answer","r":1,"v":...}, or "e" with what it threw
        if (is_array($msg) && ($msg['t'] ?? null) === 'answer') {
            $this->js->answered($msg['r'] ?? null, $msg['v'] ?? null, $msg['e'] ?? null);
            return;
        }
        $id = is_array($msg) ? ($msg['id'] ?? null) : null;
        if (!is_array($msg) || !is_string($id)) {
            return;
        }
        $method = $msg['m'] ?? null;
        $this->cause = match ($msg['t'] ?? null) {
            'call' => 'call "' . (is_string($method) ? strtok($method, '~') : '') . '"',
            'invoke' => 'invoke "' . (is_string($method) ? $method : '') . '"',
            default => 'mount',
        };
        // In dev the browser's console asks what a component holds: live.inspect('c0')
        if (($msg['t'] ?? null) === 'inspect') {
            if ($this->live->isDev()) {
                ($this->send)(json_encode(['t' => 'inspection', 'id' => $id, 'state' => $this->inspect($id)], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            }
            return;
        }
        if ($this->closedIfExpired()) {
            return;
        }
        $this->started = hrtime(true);
        try {
            match ($msg['t'] ?? null) {
                'mount' => $this->mount($id, $msg['c'] ?? null, $msg['p'] ?? [], $msg['s'] ?? null),
                'call' => $this->call($id, $method, $msg['a'] ?? []),
                'invoke' => $this->invoke($id, $method, $msg['a'] ?? [], $msg['r'] ?? null),
                default => throw new InvalidArgumentException('Unknown message type'),
            };
        } catch (Throwable $e) {
            $this->failed($id, $e, $this->nodes[$id]->selector ?? (is_string($msg['c'] ?? null) ? $msg['c'] : null));
        }
        $this->js->flush();
        $this->trace();
        $this->navigate();
        $this->query();
    }

    /**
     * In dev: what the last action, timer or broadcast cost, for the browser's console (`localStorage.liveDebug =
     * '1'`), with warnings where it points at a problem.
     */
    private function trace(): void
    {
        $renders = $this->renders;
        $this->renders = [];
        if (!$this->live->isDev()) {
            return;
        }
        $ms = round((hrtime(true) - $this->started) / 1e6, 2);
        // By what they are about: the log gets each once, though the numbers in them change
        $warnings = [];
        if ($ms > self::SLOW_MS && $renders !== []) {
            $warnings["slow $this->cause"] = "$this->cause took $ms ms and rendered " . count($renders) . ' components: the whole tab renders on every change';
        }
        foreach ($renders as [, $selector, , $bytes]) {
            if ($bytes > self::BIG_BYTES) {
                $warnings["big $selector"] = "<$selector> sent " . round($bytes / 1024) . ' KB in one message: a list without paging?';
            }
        }
        if (count($this->nodes) > self::MANY_COMPONENTS) {
            $warnings['crowded'] = count($this->nodes) . ' components in this tab, at most ' . $this->live->maxComponents() . ' top-level ones are allowed';
        }
        if (str_starts_with($this->cause, '#[Every]') && array_filter($renders, static fn (array $r) => $r[3] !== null) !== []) {
            $now = microtime(true);
            $this->ticks = [...array_filter($this->ticks, static fn (float $at) => $at > $now - 1), $now];
            if (count($this->ticks) > self::TIMER_MESSAGES_PER_SECOND) {
                $warnings['flooding'] = 'timers sent ' . count($this->ticks) . ' renders in one second';
            }
        }
        foreach ($warnings as $kind => $warning) {
            $this->live->notice($warning, $kind);
        }
        ($this->send)(json_encode(['t' => 'trace', 'cause' => $this->cause, 'ms' => $ms, 'renders' => $renders, 'warnings' => array_values($warnings)], JSON_THROW_ON_ERROR));
    }

    /**
     * In dev: a component's inputs, its own state, its children, timers and the tab's services, for live.inspect().
     * Objects show as their class: the browser gets no service's content.
     *
     * @return array<string, mixed>|null
     */
    private function inspect(string $id): ?array
    {
        $node = $this->nodes[$id] ?? null;
        if ($node === null) {
            return null;
        }
        $state = [];
        foreach ((new ReflectionObject($node->component))->getProperties() as $property) {
            if (!$property->isStatic()) {
                $state[$property->getName()] = $property->isInitialized($node->component) ? self::shown($property->getValue($node->component)) : '(not set)';
            }
        }
        return [
            'selector' => $node->selector,
            'class' => $node->component::class,
            'inputs' => array_map(self::shown(...), $node->inputs),
            'state' => $state,
            'children' => array_map(static fn (Node $child) => "$child->id <$child->selector>", array_values($node->children)),
            'timers' => count($node->timers),
            'services' => $this->services->classes(),
        ];
    }

    private static function shown(mixed $value, int $depth = 0): mixed
    {
        return match (true) {
            is_object($value) => '<' . $value::class . '>',
            is_array($value) => $depth > 3 ? '[…]' : array_map(static fn (mixed $item) => self::shown($item, $depth + 1), array_slice($value, 0, 50, true)),
            is_resource($value) => '<resource>',
            is_float($value) && !is_finite($value) => is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF'),
            default => $value,
        };
    }

    /**
     * #[Input(query: ...)] properties of the top-level components that changed since they were last sent: the
     * browser writes them into its address, so the page can be shared and reloaded as it is, and into the inputs
     * it mounts with after a lost connection.
     */
    private function query(): void
    {
        foreach ($this->nodes as $node) {
            if ($node->root !== null) {
                continue;
            }
            [$query, $inputs] = $this->live->queryOf($node->component);
            if ($query === [] || ($this->queries[$node->id] ?? null) === $query) {
                continue;
            }
            $first = !isset($this->queries[$node->id]);
            $this->queries[$node->id] = $query;
            // The first state is what the page's address says already
            if (!$first) {
                ($this->send)(json_encode(['t' => 'query', 'id' => $node->id, 'q' => $query, 'i' => $inputs], JSON_THROW_ON_ERROR));
            }
        }
    }

    /** An action asked for another page: the browser goes there. */
    private function navigate(): void
    {
        $url = $this->connection->takeNavigation();
        if ($url !== null) {
            ($this->send)(json_encode(['t' => 'navigate', 'url' => $url], JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Whether $request belongs to the user this circuit was opened for: $request->principal's sub, as Io keeps it. Without
     * one (anonymous visitors, a login by session cookie) the same cookies, which the tab's #[Scoped] services were
     * built from.
     */
    public function sameUser(Request $request): bool
    {
        return self::user($this->connection->request) === self::user($request);
    }

    /**
     * A login that expired since the connection opened is none: the connection is closed, the browser connects
     * again through the app's middlewares, and the circuit starts over for whoever it is then. Before every
     * call, timer and render: none of them reaches a tab whose user is signed out.
     */
    private function closedIfExpired(): bool
    {
        $exp = $this->connection->request->principal['exp'] ?? null;
        if (!(is_int($exp) || is_float($exp)) || $exp > time()) {
            return false;
        }
        $this->live->notice('the login of a connection expired: it is closed, so that the browser connects again');
        ($this->close)();
        return true;
    }

    private static function user(Request $request): string
    {
        $subject = $request->principal['sub'] ?? null;
        if ($subject !== null) {
            return 'sub:' . json_encode($subject, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        $cookies = $request->cookies;
        ksort($cookies);
        $json = json_encode($cookies, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        return 'cookies:' . hash('sha256', $json);
    }

    /** @internal An answer of the browser's JavaScript, which an action that waits for it can't wait behind */
    public static function isAnswer(string $message): bool
    {
        return str_starts_with($message, '{"t":"answer"');
    }

    /** @internal The tab's #[Scoped] services: Testing\Tab puts its fakes there */
    public function services(): Scope
    {
        return $this->services;
    }

    /** @internal A component of the tab by ID, for Testing\Mounted */
    public function byId(string $id): ?Node
    {
        return $this->nodes[$id] ?? null;
    }

    public function isEmpty(): bool
    {
        return $this->nodes === [];
    }

    /** The browser is gone for good: every timer stops, the components are dropped. */
    public function close(): void
    {
        $this->within(function (): void {
            foreach ($this->nodes as $node) {
                $this->disconnected($node);
            }
        });
        // Also what failed to mount: those components never got a node
        $this->live->forget('tab ' . spl_object_id($this));
        $this->detach();
        $this->queue = [];
        $this->waitingTopics = null;
        $this->nodes = [];
        $this->roots = 0;
    }

    /**
     * The connection dropped, the browser may come back: timers pause, nothing is sent until reattach(), and the
     * components' #[Offline] methods run.
     */
    public function detach(): void
    {
        $online = $this->js->connected;
        foreach ($this->nodes as $node) {
            foreach ($node->timers as $cancel) {
                $cancel();
            }
            $node->timers = [];
        }
        $this->send = static fn () => null;
        $this->js->connected(false);
        $this->broadcast->disconnect($this);
        if (!$online) {
            return;
        }
        $this->within(function (): void {
            foreach ($this->nodes as $node) {
                $this->hooks($node, Offline::class);
            }
        });
    }

    /**
     * The browser is back on a new connection: timers run again, and every top-level component renders, since
     * the browser missed whatever changed in between. The components' #[Online] methods run before that render.
     *
     * @param Closure(string): void $send
     * @param (Closure(): void)|null $close Closes the new connection
     * @param string|null $page The page the browser is on, as it reported it
     */
    public function reattach(Closure $send, ?Request $request = null, ?Closure $close = null, ?string $page = null): void
    {
        // Called by the new connection, with its request's values
        $offline = !$this->js->connected;
        $this->context = FiberLocal::capture();
        $this->send = $send;
        $this->js->connected(true);
        $this->close = $close ?? $this->close;
        $this->broadcast->connect($this);
        if ($request !== null) {
            $this->connection->reconnected($request, $page);
        }
        foreach ($this->nodes as $node) {
            $this->startTimers($node);
        }
        $this->serial(function () use ($offline): void {
            // On the page before the connection dropped: back online
            if ($offline) {
                foreach ($this->nodes as $node) {
                    $this->hooks($node, Online::class);
                }
            }
            // Placed while no browser was there: it comes onto the page with this render
            foreach ($this->nodes as $node) {
                if ($node->connected) {
                    continue;
                }
                try {
                    $this->connected($node);
                } catch (Throwable $e) {
                    $this->failed($node->id, $e, $node->selector);
                }
            }
            $this->renderAll(false, 'reconnect', []);
        });
    }

    /** Logged; the browser learns that the component failed, and in dev what happened. */
    private function failed(string $id, Throwable $e, ?string $selector): void
    {
        ($this->report)($e);
        // Its next good render goes to the browser even if its HTML is the same as before: that clears the error
        $root = $this->nodes[explode('.', $id)[0]] ?? null;
        if ($root !== null) {
            $root->sent = null;
        }
        $error = $this->live->isDev() ? Failure::describe($e, $this->cause, $selector) : true;
        $this->live->failed($this->key($id), $error === true ? null : $error);
        ($this->send)(json_encode(['id' => $id, 'error' => $error], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** A top-level component of this tab, children included: what the editor shows until it renders again. */
    private function key(string $id): string
    {
        return 'tab ' . spl_object_id($this) . ' ' . explode('.', $id)[0];
    }

    /**
     * @internal In dev: a saved template that does not compile ($e), or compiles again (null). The browser shows it
     * until it compiles.
     */
    public function problem(string $file, ?Throwable $e): void
    {
        if ($this->live->isDev()) {
            $error = $e === null ? null : Failure::describe($e, 'template saved');
            ($this->send)(json_encode(['t' => 'problem', 'key' => $file, 'error' => $error], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }

    /** @param mixed $state In dev, after PHP reloaded: what the browser kept of the component and its children, sealed */
    private function mount(string $id, mixed $selector, mixed $inputs, mixed $state = null): void
    {
        // Only in dev, and only what the server sealed: the browser must never set what is not an input
        if ($this->live->isDev() && is_string($state)) {
            foreach (self::unseal($state) as $of => $properties) {
                if (($of === $id || str_starts_with((string) $of, "$id/")) && is_array($properties)) {
                    $this->restore[(string) $of] = $properties;
                }
            }
        }
        // A dot belongs to the IDs of children, which the server numbers itself
        if ($id === '' || str_contains($id, '.') || isset($this->nodes[$id]) || $this->roots >= $this->live->maxComponents()) {
            throw new InvalidArgumentException("Cannot mount component '$id'");
        }
        if (!is_string($selector) || !is_array($inputs) || ($inputs !== [] && array_is_list($inputs))) {
            throw new InvalidArgumentException('mount needs a selector and inputs as an object');
        }
        [$component, $template] = $this->live->create($selector, $inputs, $this->services);
        $node = $this->node($id, $selector, $component, $template, null);
        try {
            $this->render($node);
        } catch (Throwable $e) {
            // Never shown, never there: its ID stays free and its timers stop
            $this->remove($node);
            throw $e;
        }
        $this->roots++;
    }

    private function call(string $id, mixed $method, mixed $args): void
    {
        $node = $this->nodes[$id] ?? throw new InvalidArgumentException("No component '$id'");
        if (!is_string($method) || !is_array($args) || !array_is_list($args)) {
            throw new InvalidArgumentException('call needs a method and a list of arguments');
        }
        // An event brings one value at most (the field's value, the form, data-arg): more would let the browser fill
        // parameters the template never gives it, such as save(bool $publish = false)
        if (count($args) > 1) {
            throw new InvalidArgumentException('A call takes at most one value from the browser');
        }
        $files = 0;
        foreach ($args as $i => $arg) {
            $args[$i] = self::files($arg, $files);
        }
        $bound = $node->calls[$method] ?? $node->lastCalls[$method] ?? null;
        $before = [];
        if ($bound !== null) {
            // A call a render bound: its arguments first, then what the event brings
            [$method, $before] = $bound;
        } elseif (!str_contains($method, '~') && !in_array($method, $node->template->actions, true)) {
            // Only what the template wires up: a public method elsewhere in the class stays out of reach
            throw new InvalidArgumentException("'$method' is no method the template names");
        } else {
            // Not in the last two renders sent: a button an @if left out, or one from a render that is gone (the browser
            // has the newer one or gets it, the click was on what changed)
            return;
        }
        $reflection = new ReflectionMethod($node->component, $method);
        if (!$reflection->isPublic() || $reflection->isStatic()) {
            throw new InvalidArgumentException("'$method' is not a public method");
        }
        // What the browser sends, as the parameter it fills takes it: a value that does not fit is refused like a
        // call on what changed, without a TypeError for the component
        $parameters = $reflection->getParameters();
        foreach ($args as $i => $arg) {
            $parameter = $parameters[count($before) + $i] ?? null;
            if ($parameter === null) {
                continue;
            }
            [$fits, $args[$i]] = Argument::convert($parameter, $arg);
            if (!$fits) {
                $this->live->notice("call \"$method\": refused a value from the browser that " . $node->component::class . "::$method() does not take for \${$parameter->getName()} (" . $parameter->getType() . ')');
                return;
            }
        }
        $args = [...$before, ...$args];
        $this->live->guard($node->component::class, $method, $this->connection->request);
        try {
            $reflection->invokeArgs($node->component, $args);
        } finally {
            // A method that throws may have changed something before
            $this->changed();
        }
    }

    /**
     * The page's JavaScript calls a #[JsInvokable] method, with as many values as it likes, and gets an answer in any
     * case, once what the method changed is rendered: {"t":"return","r":1,"v":...}, or "error":true without details.
     */
    private function invoke(string $id, mixed $method, mixed $args, mixed $return): void
    {
        try {
            $value = $this->invoked($id, $method, $args);
            $answer = json_encode(['t' => 'return', 'r' => $return, 'v' => $value], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (Throwable $e) {
            ($this->send)(json_encode(['t' => 'return', 'r' => $return, 'error' => true], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            throw $e;
        }
        ($this->send)($answer);
    }

    private function invoked(string $id, mixed $method, mixed $args): mixed
    {
        $node = $this->nodes[$id] ?? throw new InvalidArgumentException("No component '$id'");
        if (!is_string($method) || !is_array($args) || !array_is_list($args)) {
            throw new InvalidArgumentException('invoke needs a method and a list of arguments');
        }
        // Only what the class marks: every other public method stays out of reach
        $reflection = method_exists($node->component, $method) ? new ReflectionMethod($node->component, $method) : null;
        if ($reflection === null || !$reflection->isPublic() || $reflection->isStatic() || $reflection->getAttributes(JsInvokable::class) === []) {
            throw new InvalidArgumentException("'$method' is no #[JsInvokable] method");
        }
        $parameters = $reflection->getParameters();
        foreach ($args as $i => $arg) {
            $parameter = $parameters[$i] ?? null;
            [$fits, $args[$i]] = $parameter === null || $parameter->isVariadic() ? [false, null] : Argument::convert($parameter, $arg);
            if (!$fits) {
                throw new InvalidArgumentException("invoke \"$method\": refused a value from the browser for parameter $i");
            }
        }
        $this->live->guard($node->component::class, $method, $this->connection->request);
        try {
            return $reflection->invokeArgs($node->component, $args);
        } finally {
            // A method that throws may have changed something before
            $this->changed();
        }
    }

    /**
     * A file from the browser comes as {"$file": {"name", "type", "data"}}, its content base64-encoded; the method
     * gets it as an UploadedFile. Everything else stays as it came.
     */
    private static function files(mixed $value, int &$count): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $file = $value['$file'] ?? null;
        if (count($value) !== 1 || !is_array($file)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::files($item, $count);
            }
            return $value;
        }
        if (++$count > self::MAX_FILES) {
            throw new InvalidArgumentException('At most ' . self::MAX_FILES . ' files per call');
        }
        $data = base64_decode(is_string($file['data'] ?? null) ? $file['data'] : '', true);
        if ($data === false) {
            throw new InvalidArgumentException('A file needs its content base64-encoded');
        }
        $name = basename(str_replace('\\', '/', is_string($file['name'] ?? null) ? $file['name'] : ''));
        // Neither a directory of its own nor its parent
        $name = in_array($name, ['.', '..'], true) ? '' : $name;
        return new UploadedFile(
            $name,
            is_string($file['type'] ?? null) ? $file['type'] : '',
            strlen($data),
            static fn (): string => $data,
            static function (string $path) use ($data): void {
                // Under Tenma without blocking the worker
                if (class_exists(\FileSystem\FileInfo::class, false)) {
                    new \FileSystem\FileInfo($path)->write($data);
                } elseif (file_put_contents($path, $data) === false) {
                    throw new \RuntimeException("Could not write the upload to '$path'");
                }
            },
        );
    }

    private function node(string $id, string $selector, object $component, Template $template, ?Node $root, ?string $path = null): Node
    {
        $node = $this->nodes[$id] = new Node($id, $selector, $component, $template, $root);
        // By selector and key, not by ID: a child that moved or whose sibling went keeps its own state
        $node->path = $path ?? $id;
        if (isset($this->restore[$node->path])) {
            $this->restoreState($component, $this->restore[$node->path]);
            unset($this->restore[$node->path]);
        }
        $this->references($node);
        if ($this->js->connected) {
            $this->connected($node);
        }
        $this->startTimers($node);
        return $node;
    }

    /** Runs a component's #[Connected] methods: it is on a page with a browser. */
    private function connected(Node $node): void
    {
        $node->connected = true;
        foreach ((new ReflectionObject($node->component))->getMethods() as $method) {
            if ($method->getAttributes(Connected::class) !== []) {
                $method->invoke($node->component);
            }
        }
    }

    /** Runs a component's #[Disconnected] methods once, if its #[Connected] ones ran: it left the page for good. */
    private function disconnected(Node $node): void
    {
        $this->hooks($node, Disconnected::class);
        $node->connected = false;
    }

    /**
     * Runs a component's methods that carry the attribute, if its #[Connected] ones ran. What fails is logged.
     *
     * @param class-string $attribute
     */
    private function hooks(Node $node, string $attribute): void
    {
        if (!$node->connected) {
            return;
        }
        foreach ((new ReflectionObject($node->component))->getMethods() as $method) {
            if ($method->getAttributes($attribute) === []) {
                continue;
            }
            try {
                $method->invoke($node->component);
            } catch (Throwable $e) {
                ($this->report)($e);
            }
        }
    }

    /** Fills a component's #[Ref] properties with the elements of its template they name. */
    private function references(Node $node): void
    {
        foreach ((new ReflectionObject($node->component))->getProperties() as $property) {
            if ($property->getAttributes(Ref::class) === []) {
                continue;
            }
            $type = $property->getType();
            if (!$type instanceof ReflectionNamedType || $type->getName() !== ElementReference::class) {
                throw new LogicException($node->component::class . '::$' . $property->getName() . ' is a #[Ref] and must be an ElementReference');
            }
            $property->setValue($node->component, new ElementReference($node->id, $property->getName()));
        }
    }

    /**
     * In dev: what a component holds that the browser can keep across a reload of PHP: its own properties with
     * plain values, by the component's path, children included. Services, objects and closures start over.
     *
     * @return array<string, array<string, mixed>>
     */
    private function states(Node $node): array
    {
        $state = [];
        foreach ((new ReflectionObject($node->component))->getProperties() as $property) {
            if ($property->isStatic() || !$property->isInitialized($node->component) || $property->getAttributes(Inject::class) !== []) {
                continue;
            }
            $value = $property->getValue($node->component);
            if (self::plain($value)) {
                $state[$property->getName()] = $value;
            }
        }
        $states = [$node->path => $state];
        foreach ($node->children as $child) {
            $states += $this->states($child);
        }
        return $states;
    }

    /**
     * In dev: the state the browser keeps across a reload of PHP, sealed so that it can neither read nor change it.
     *
     * @param array<string, array<string, mixed>> $states
     */
    private static function seal(array $states): string
    {
        $json = json_encode($states, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($json, $nonce, self::sealKey()));
    }

    /** @return array<array-key, mixed> What seal() sealed; nothing for what the browser made up or changed */
    private static function unseal(string $sealed): array
    {
        $bytes = base64_decode($sealed, true);
        if ($bytes === false || strlen($bytes) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return [];
        }
        $nonce = substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $json = sodium_crypto_secretbox_open($box, $nonce, self::sealKey());
        $states = $json === false ? null : json_decode($json, true);

        return is_array($states) ? $states : [];
    }

    /**
     * The key of seal(). In a file only the user can read, because it must outlive a reload of PHP. Workers that
     * race to create it each rename a whole key into place, and every call reads the one that won.
     */
    private static function sealKey(): string
    {
        $file = sys_get_temp_dir() . '/io-live-' . getmyuid() . '.key';
        $key = @file_get_contents($file);
        if (is_string($key) && strlen($key) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return $key;
        }

        $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $partial = $file . '.' . bin2hex(random_bytes(4));
        // Private before the key goes in
        touch($partial);
        chmod($partial, 0600);
        file_put_contents($partial, $key);
        rename($partial, $file);

        return $key;
    }

    /** What JSON carries as it is: NAN and INF are no JSON numbers */
    private static function plain(mixed $value): bool
    {
        return (is_scalar($value) && !(is_float($value) && !is_finite($value))) || $value === null || (is_array($value) && array_all($value, self::plain(...)));
    }

    /**
     * Puts what the browser kept back, where the new code still has the property and its type takes the value.
     *
     * @param array<array-key, mixed> $state
     */
    private function restoreState(object $component, array $state): void
    {
        $reflection = new ReflectionObject($component);
        foreach ($state as $name => $value) {
            $name = (string) $name;
            $property = $reflection->hasProperty($name) ? $reflection->getProperty($name) : null;
            try {
                if ($property === null || $property->isStatic() || $property->getAttributes(Inject::class) !== []) {
                    throw new LogicException('gone');
                }
                $property->setValue($component, $value);
            } catch (Throwable) {
                $this->live->notice('a reload of PHP dropped ' . $component::class . "::\$$name: the new code has no such property, or its type takes the old value no longer");
            }
        }
    }

    private function startTimers(Node $node): void
    {
        foreach ((new ReflectionObject($node->component))->getMethods() as $method) {
            foreach ($method->getAttributes(Every::class) as $attribute) {
                $node->timers[] = ($this->every)($attribute->newInstance()->seconds, $this->timer($node, $method));
            }
        }
    }

    /**
     * The callback of an #[Every] method's timer. A tick is skipped while the last one still waits or runs: the clock
     * does not wait for a slow method.
     *
     * @return Closure(): void
     */
    private function timer(Node $node, ReflectionMethod $method): Closure
    {
        $busy = false;
        return function () use (&$busy, $node, $method): void {
            if ($busy) {
                return;
            }
            $busy = true;
            $this->serial(function () use (&$busy, $node, $method): void {
                try {
                    $this->tick($node, $method);
                } finally {
                    $busy = false;
                }
            });
        };
    }

    private function tick(Node $node, ReflectionMethod $method): void
    {
        // It waited for its turn: the component may be gone by now
        if (($this->nodes[$node->id] ?? null) !== $node || $this->closedIfExpired()) {
            return;
        }
        // A timer the user may not run as a click is skipped: its #[Role] or #[Permissions] hold for both
        try {
            $this->live->guard($node->component::class, $method->getName(), $this->connection->request);
        } catch (Throwable) {
            return;
        }
        $this->cause = '#[Every] ' . $method->getName();
        $this->started = hrtime(true);
        // As an action: a failure shows on the component, what changed before it still renders
        try {
            $method->invoke($node->component);
        } catch (Throwable $e) {
            $this->failed($node->id, $e, $node->selector);
        } finally {
            $this->changed();
        }
        $this->js->flush();
        $this->trace();
        $this->navigate();
        $this->query();
    }

    /**
     * After an action or a timer: every top-level component renders, and those whose HTML changed go to the
     * browser. A child calling back into its parent, or a #[Scoped] service shared with another top-level
     * component, needs no bookkeeping that way.
     *
     * Broadcast calls it for changes made elsewhere, with $topics only for the top-level components that hold one
     * whose #[Topics] method names one of them.
     *
     * ponytail: renders the whole tab on every change; track what each render read once tabs get big
     *
     * @param list<string> $topics
     * @internal
     */
    public function changed(bool $onlyIfChanged = true, ?string $cause = null, array $topics = []): void
    {
        if ($this->closedIfExpired()) {
            return;
        }
        if ($cause === null) {
            $this->renderAll($onlyIfChanged, null, $topics);
            return;
        }
        // From outside an action or a timer (a broadcast, a reconnect): in its turn, with the tab's own request
        // values. A reconnect sends everything, whatever else waits
        if (!$onlyIfChanged) {
            $this->serial(fn () => $this->renderAll(false, $cause, $topics));
            return;
        }
        // Broadcasts that wait become one: a tab that is busy or behind holds on to no more than that
        if ($this->waitingTopics !== null) {
            $this->waitingTopics = $this->waitingTopics === [] || $topics === [] ? [] : array_values(array_unique([...$this->waitingTopics, ...$topics]));
            return;
        }
        $this->waitingTopics = $topics;
        $this->serial(function () use ($cause): void {
            $topics = $this->waitingTopics ?? [];
            $this->waitingTopics = null;
            $this->renderAll(true, $cause, $topics);
        });
    }

    /** @param list<string> $topics */
    private function renderAll(bool $onlyIfChanged, ?string $cause, array $topics): void
    {
        $listening = $topics === [] ? null : $this->listening($topics);
        // A tab where no component names a topic does nothing, not even a trace
        if ($listening === []) {
            return;
        }
        $this->cause = $cause ?? $this->cause;
        // From outside an action or a timer (a broadcast, a reconnect): a trace of its own
        if ($cause !== null) {
            $this->started = hrtime(true);
        }
        foreach ($this->nodes as $node) {
            if ($node->root !== null || ($listening !== null && !isset($listening[$node->id]))) {
                continue;
            }
            // A component whose render fails doesn't hold back the others
            try {
                $this->render($node, $onlyIfChanged);
            } catch (Throwable $e) {
                $this->failed($node->id, $e, $node->selector);
            }
        }
        if ($cause !== null) {
            $this->js->flush();
            $this->trace();
        }
    }

    /**
     * The top-level components that hold a component whose #[Topics] method names one of $topics, by ID.
     *
     * @param list<string> $topics
     * @return array<string, true>
     */
    private function listening(array $topics): array
    {
        $listening = [];
        foreach ($this->nodes as $node) {
            $root = $node->root ?? $node;
            if (isset($listening[$root->id])) {
                continue;
            }
            $method = self::topicsMethod($node->component);
            if ($method === null) {
                continue;
            }
            // A topics method that fails shows on its component, the others still hear the broadcast
            try {
                $names = $method->invoke($node->component);
            } catch (Throwable $e) {
                $this->failed($node->id, $e, $node->selector);
                continue;
            }
            $names = is_array($names) ? array_filter($names, is_string(...)) : [];
            if (array_intersect($names, $topics) !== []) {
                $listening[$root->id] = true;
            }
        }
        return $listening;
    }

    /** The component's #[Topics] method, or null when it has none. */
    private static function topicsMethod(object $component): ?ReflectionMethod
    {
        if (!array_key_exists($component::class, self::$topicsMethods)) {
            self::$topicsMethods[$component::class] = null;
            foreach ((new ReflectionObject($component))->getMethods() as $method) {
                if ($method->getAttributes(Topics::class) !== []) {
                    self::$topicsMethods[$component::class] = $method;
                }
            }
        }
        return self::$topicsMethods[$component::class];
    }

    private function render(Node $node, bool $onlyIfChanged = false): void
    {
        if (!isset($this->nodes[$node->id])) {
            return;
        }
        $started = hrtime(true);
        $html = $this->html($node);
        $this->live->failed($this->key($node->id), null);
        $message = null;
        if (!$onlyIfChanged || $html !== $node->sent) {
            $node->sent = $html;
            // In dev the browser keeps the state, for a reload of PHP
            $message = json_encode(['id' => $node->id, 'html' => $html] + ($this->live->isDev() ? ['state' => self::seal($this->states($node))] : []), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            ($this->send)($message);
            self::sentCalls($node);
        }
        $this->renders[] = [$node->id, $node->selector, round((hrtime(true) - $started) / 1e6, 2), $message === null ? null : strlen($message)];
    }

    /** A render went to the browser: the calls of the one before are what a click on its way may still name. */
    private static function sentCalls(Node $node): void
    {
        $node->lastCalls = $node->priorCalls;
        foreach ($node->children as $child) {
            self::sentCalls($child);
        }
    }

    /** The node's template, with its children's tags rendered; children no longer placed are removed. */
    private function html(Node $node): string
    {
        $node->template = $this->live->template($node->selector) ?? $node->template;
        $positions = [];
        $placed = [];
        $node->priorCalls = $node->calls;
        $node->calls = [];
        // The same method with the same values and objects gets the same ID in every render: a list that is
        // reordered keeps its IDs, an item that is gone takes its ID along
        $action = function (string $method, ?array $args = null) use ($node): string {
            $id = $args === null ? $method : $method . '~' . hash('xxh3', $this->identity($args));
            $node->calls[$id] = [$method, array_values($args ?? [])];
            return $id;
        };
        $child = function (string $selector, array $inputs) use ($node, &$positions, &$placed): string {
            $key = $inputs['key'] ?? null;
            unset($inputs['key']);
            if ($key !== null && !is_scalar($key)) {
                throw new LogicException("The key of <$selector> must be a scalar");
            }
            // Identity across renders: the key if there is one, otherwise the position among its siblings of that tag
            $key = $selector . ($key !== null ? '=' . $key : '#' . ($positions[$selector] = ($positions[$selector] ?? 0) + 1));
            if (isset($placed[$key])) {
                throw new LogicException("Two <$selector> children with the same key in one template");
            }
            $placed[$key] = true;
            $child = $node->children[$key] ?? null;
            if ($child === null) {
                [$component, $template] = $this->live->create($selector, $inputs, $this->services);
                $child = $node->children[$key] = $this->node($node->id . '.' . $node->next++, $selector, $component, $template, $node->root ?? $node, "$node->path/$key");
            } else {
                // Only inputs whose value changed are set again, the child keeps what it changed itself
                $this->live->setInputs($child->component, $selector, array_filter(
                    $inputs,
                    static fn (mixed $value, string|int $name) => !array_key_exists($name, $child->inputs) || $child->inputs[$name] !== $value,
                    ARRAY_FILTER_USE_BOTH,
                ));
            }
            $child->inputs = $inputs;
            return sprintf('<%1$s data-live data-live-id="%2$s">%3$s</%1$s>', $selector, htmlspecialchars($child->id, ENT_QUOTES), $this->html($child));
        };
        try {
            $html = $node->template->render($node->component, $child, $action, $this->live->helper(...), fn (string $view, mixed $model = null): Html => $this->live->include($view, $model, $this->connection->request));
        } catch (Throwable $e) {
            // The browser still shows the last good render: its buttons stay
            $node->calls = $node->priorCalls;
            throw $e;
        }
        foreach (array_diff_key($node->children, $placed) as $key => $gone) {
            $this->remove($gone);
            unset($node->children[$key]);
        }
        return $html;
    }

    /**
     * Values by value. An enum case, or an object that cannot change (a readonly class, or one whose properties are
     * all readonly), by its class and its properties: the same row built again by the next render is the same.
     * An object of a class with a public int or string `id`, by its class and that id: a row loaded again is the
     * same row, and the call gets the newest one. Any other object by a number the circuit never gives again: PHP
     * reuses an object's spl_object_id once it is freed, and a late click on a removed item would hit the item that
     * got its id.
     *
     * @param array<int, true> $inside The objects whose properties are being read, by spl_object_id: against a cycle
     */
    private function identity(mixed $value, array $inside = []): string
    {
        if ($value instanceof \UnitEnum) {
            return 'e' . serialize($value::class . '::' . $value->name);
        }
        if (is_object($value)) {
            $properties = isset($inside[spl_object_id($value)]) ? null : self::immutable($value);
            if ($properties === null) {
                // A stdClass has no class to tell an article from a comment with the same id
                $key = $value instanceof \stdClass ? null : (get_object_vars($value)['id'] ?? null);
                return is_int($key) || is_string($key)
                    ? 'k' . serialize($value::class) . serialize($key)
                    : 'o' . ($this->objects[$value] ??= $this->nextObject++) . ';';
            }
            return 'v' . serialize($value::class) . $this->identity($properties, $inside + [spl_object_id($value) => true]);
        }
        if (!is_array($value)) {
            return serialize($value);
        }
        $identity = '[';
        foreach ($value as $key => $item) {
            $identity .= serialize($key) . $this->identity($item, $inside);
        }
        return $identity . ']';
    }

    /**
     * The properties of an object that cannot change after its constructor, by name, or null for any other.
     *
     * @return array<string, mixed>|null
     */
    private static function immutable(object $object): ?array
    {
        $reflection = new ReflectionObject($object);
        $properties = array_filter($reflection->getProperties(), static fn (\ReflectionProperty $p) => !$p->isStatic());
        if ($object instanceof Closure || (!$reflection->isReadOnly() && ($properties === [] || !array_all($properties, static fn (\ReflectionProperty $p) => $p->isReadOnly())))) {
            return null;
        }
        $values = [];
        foreach ($properties as $property) {
            if (!$property->isInitialized($object)) {
                return null;
            }
            $values[$property->getDeclaringClass()->getName() . '::' . $property->getName()] = $property->getValue($object);
        }
        return $values;
    }

    private function remove(Node $node): void
    {
        foreach ($node->children as $child) {
            $this->remove($child);
        }
        foreach ($node->timers as $cancel) {
            $cancel();
        }
        $this->disconnected($node);
        unset($this->nodes[$node->id]);
    }
}
