<?php

namespace Io\Live\Tests;

use LogicException;
use PHPUnit\Framework\TestCase;
use Throwable;
use Io\Container;
use Io\Environment;
use Io\Logger;
use Io\Live\{Circuit, Connection, Js, JsException, LiveOptions, LivePlugin};
use Io\Live\Tests\Fixtures\{Bridge, Plotter, Studio};

final class JsTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    /** @var list<Throwable> */
    private array $reported = [];

    private ?Circuit $circuit = null;

    /** @var array<string, mixed> The next answer of the browser, as it sends it */
    private array $answer = ['v' => 'dark'];

    /** @param list<class-string> $components */
    private function plugin(array $components = [Bridge::class]): LivePlugin
    {
        $live = new LivePlugin($components);
        $live->boot(new Container(), new class extends Environment {
            public function __construct()
            {
            }

            public function isDev(): bool
            {
                return false;
            }
        }, new Logger(), new LiveOptions());
        return $live;
    }

    private function mounted(): Circuit
    {
        $this->circuit = new Circuit(
            $this->plugin(),
            function (string $message): void {
                $message = json_decode($message, true);
                $this->sent[] = $message;
                if (($message['t'] ?? null) === 'js' && isset($message['r'])) {
                    $this->circuit?->handle(json_encode(['t' => 'answer', 'r' => $message['r'], ...$this->answer], JSON_THROW_ON_ERROR));
                }
            },
            function (Throwable $e): void {
                $this->reported[] = $e;
            },
            static fn (): \Closure => static fn () => null,
        );
        $this->handle(['t' => 'mount', 'id' => 'c0', 'c' => 'test-bridge', 'p' => (object) []]);
        $this->sent = [];
        return $this->circuit;
    }

    /** @param array<string, mixed> $message */
    private function handle(array $message): void
    {
        ($this->circuit ?? throw new LogicException('no circuit'))->handle(json_encode($message, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function only(string $type): array
    {
        $found = array_values(array_filter($this->sent, static fn (array $m) => ($m['t'] ?? null) === $type));
        $this->assertCount(1, $found);
        return $found[0];
    }

    public function testInvokeGivesTheActionWhatTheBrowserAnswered(): void
    {
        $this->mounted();
        $this->handle(['t' => 'call', 'id' => 'c0', 'm' => 'read', 'a' => []]);

        $call = $this->only('js');
        $this->assertSame(['localStorage.getItem', ['theme']], [$call['f'], $call['a']]);
        $this->assertStringContainsString('<p>dark</p>', (string) end($this->sent)['html']);
    }

    public function testAFunctionThatThrowsThrowsInTheAction(): void
    {
        $this->mounted();
        $this->answer = ['e' => 'quota exceeded'];
        $this->handle(['t' => 'call', 'id' => 'c0', 'm' => 'read', 'a' => []]);

        $this->assertStringContainsString('localStorage.getItem(): quota exceeded', (string) end($this->sent)['html']);
    }

    public function testAnAnswerNobodyAskedForIsIgnored(): void
    {
        $this->mounted();
        $this->handle(['t' => 'answer', 'r' => 99, 'v' => 'x']);
        $this->handle(['t' => 'answer', 'r' => 'nonsense']);

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->reported);
    }

    public function testInvokeVoidRunsBehindTheRenderOfItsAction(): void
    {
        $this->mounted();
        $this->handle(['t' => 'call', 'id' => 'c0', 'm' => 'draw', 'a' => []]);

        $this->assertStringContainsString('drawn', (string) $this->sent[0]['html']);
        $this->assertSame(['t' => 'js', 'f' => 'chart.draw', 'a' => [1, 2]], $this->sent[1]);
    }

    public function testAnElementReferenceTravelsAsTheComponentsIdAndTheElementsName(): void
    {
        $this->mounted();
        $this->handle(['t' => 'call', 'id' => 'c0', 'm' => 'plot', 'a' => []]);

        // Nothing changed to render: the call is all that goes out
        $chart = ['$liveRef' => ['c0', 'chart']];
        $this->assertSame([['t' => 'js', 'f' => 'chart.plot', 'a' => [$chart, ['on' => $chart, 'points' => [1, 2]]]]], $this->sent);
    }

    public function testARefThatIsNoElementReferenceIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('is a #[Ref] and must be an ElementReference');
        Circuit::page($this->plugin([Fixtures\Misreferenced::class]), 'test-misreferenced', []);
    }

    public function testAConnectedMethodRunsWithTheBrowserAndItsCallsFollowTheRender(): void
    {
        $this->assertStringContainsString('started 0', Circuit::page($this->plugin([Plotter::class]), 'test-plotter', []));

        $circuit = new Circuit($this->plugin([Plotter::class]), function (string $message): void {
            $this->sent[] = json_decode($message, true);
        }, static fn () => null, static fn (): \Closure => static fn () => null);
        $circuit->handle(json_encode(['t' => 'mount', 'id' => 'c0', 'c' => 'test-plotter', 'p' => (object) []], JSON_THROW_ON_ERROR));

        $this->assertStringContainsString('started 1', (string) $this->sent[0]['html']);
        $this->assertSame(['t' => 'js', 'f' => 'chart.start', 'a' => [['$liveRef' => ['c0', 'canvas']]]], $this->sent[1]);

        // A connection that comes back to the same circuit finds the component on the page already
        $circuit->detach();
        $this->sent = [];
        $circuit->reattach(function (string $message): void {
            $this->sent[] = json_decode($message, true);
        });
        $this->assertStringContainsString('started 1', (string) $this->sent[0]['html']);
        $this->assertSame([], array_values(array_filter($this->sent, static fn (array $m) => ($m['f'] ?? null) === 'chart.start')));
    }

    public function testADisconnectedMethodRunsOnceWhenTheComponentLeavesForGood(): void
    {
        $send = function (string $message): void {
            $this->sent[] = json_decode($message, true);
        };
        $stops = Plotter::$stops;
        $circuit = new Circuit($this->plugin([Plotter::class, Studio::class]), $send, static fn () => null, static fn (): \Closure => static fn () => null);
        $circuit->handle(json_encode(['t' => 'mount', 'id' => 'c0', 'c' => 'test-studio', 'p' => (object) []], JSON_THROW_ON_ERROR));

        // A dropped connection the browser comes back on is no leaving
        $circuit->detach();
        $circuit->reattach($send);
        $this->assertSame($stops, Plotter::$stops);

        // The parent's template no longer places it
        $circuit->handle(json_encode(['t' => 'call', 'id' => 'c0', 'm' => 'hide', 'a' => []], JSON_THROW_ON_ERROR));
        $this->assertSame($stops + 1, Plotter::$stops);

        // The tab closes: only what is still on it leaves
        $plotter = new Circuit($this->plugin([Plotter::class]), $send, static fn () => null, static fn (): \Closure => static fn () => null);
        $plotter->handle(json_encode(['t' => 'mount', 'id' => 'c0', 'c' => 'test-plotter', 'p' => (object) []], JSON_THROW_ON_ERROR));
        $plotter->close();
        $circuit->close();
        $this->assertSame($stops + 2, Plotter::$stops);
    }

    public function testOfflineAndOnlineMethodsRunWhenTheConnectionDropsAndComesBack(): void
    {
        $send = function (string $message): void {
            $this->sent[] = json_decode($message, true);
        };
        $circuit = new Circuit($this->plugin([Plotter::class]), $send, static fn () => null, static fn (): \Closure => static fn () => null);
        $circuit->handle(json_encode(['t' => 'mount', 'id' => 'c0', 'c' => 'test-plotter', 'p' => (object) []], JSON_THROW_ON_ERROR));
        $plotter = $circuit->byId('c0')?->component;
        $this->assertInstanceOf(Plotter::class, $plotter);

        // The connection drops twice over (its end, then parking): offline once
        $circuit->detach();
        $circuit->detach();
        $this->assertSame(1, $plotter->pauses);
        $this->assertSame(0, $plotter->resumes);

        // Back on a new connection: online, and its calls follow the render
        $this->sent = [];
        $circuit->reattach($send);
        $this->assertSame(1, $plotter->resumes);
        $this->assertSame(1, $plotter->starts);
        $js = array_values(array_filter($this->sent, static fn (array $m) => ($m['t'] ?? null) === 'js'));
        $this->assertSame([['t' => 'js', 'f' => 'chart.resume', 'a' => [['$liveRef' => ['c0', 'canvas']]]]], $js);

        // A parked tab that closes leaves for good, with no further offline
        $circuit->detach();
        $circuit->close();
        $this->assertSame(2, $plotter->pauses);
    }

    public function testInvokeVoidOnCallsAMethodOfTheElement(): void
    {
        $this->mounted();
        $this->handle(['t' => 'call', 'id' => 'c0', 'm' => 'focusChart', 'a' => []]);

        $chart = ['$liveRef' => ['c0', 'chart']];
        $this->assertSame([['t' => 'js', 'f' => 'focus', 'a' => [], 'o' => $chart]], $this->sent);
    }

    public function testRenderOutsideAnActionSendsWhatChanged(): void
    {
        $circuit = $this->mounted();
        $bridge = $circuit->byId('c0')?->component;
        $this->assertInstanceOf(Bridge::class, $bridge);

        // As a subscription callback does: the state changes, no action renders it
        $bridge->shown = 'from a channel';
        $circuit->services()->get(Connection::class)->render();

        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('from a channel', (string) $this->sent[0]['html']);
    }

    public function testInvokeVoidOutsideAnActionGoesOutAtOnce(): void
    {
        $circuit = $this->mounted();
        $this->sent = [];

        // As a subscription callback does: no action, no render after it
        $circuit->services()->get(Js::class)->invokeVoid('meter.draw', [0.5]);
        $this->assertSame([['t' => 'js', 'f' => 'meter.draw', 'a' => [[0.5]]]], $this->sent);
    }

    public function testWithoutABrowserInvokeFailsAndInvokeVoidIsDropped(): void
    {
        $circuit = $this->mounted();
        $js = $circuit->services()->get(Js::class);
        $circuit->detach();

        $js->invokeVoid('chart.draw');
        $js->flush();
        $this->assertSame([], $this->sent);
        $this->assertFalse($js->connected);
        $this->expectException(JsException::class);
        $js->invoke('chart.draw');
    }

    public function testThePagesFirstRenderHasNoBrowser(): void
    {
        $html = Circuit::page($this->plugin(), 'test-bridge', []);

        $this->assertStringContainsString('nothing', $html);
    }

    public function testJavaScriptCallsAMarkedMethodAndGetsItsValueBehindTheRender(): void
    {
        $this->mounted();
        $this->handle(['t' => 'invoke', 'id' => 'c0', 'm' => 'resize', 'a' => ['640', 'em'], 'r' => 7]);

        $this->assertStringContainsString('640em', (string) $this->sent[0]['html']);
        $this->assertSame(['t' => 'return', 'r' => 7, 'v' => '640em'], $this->only('return'));
    }

    /** @return iterable<string, array{string, list<mixed>}> */
    public static function refused(): iterable
    {
        yield 'a public method without the attribute' => ['secret', []];
        yield 'a method that does not exist' => ['nothing', []];
        yield 'a value its type does not take' => ['resize', ['wide']];
        yield 'more values than it has parameters' => ['resize', [1, 'px', 'more']];
        yield 'too few values' => ['resize', []];
        yield 'a value JSON cannot carry' => ['unsendable', []];
    }

    /** @param list<mixed> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testARefusedCallIsAnsweredWithAnError(string $method, array $args): void
    {
        $this->mounted();
        $this->handle(['t' => 'invoke', 'id' => 'c0', 'm' => $method, 'a' => $args, 'r' => 7]);

        $this->assertSame(['t' => 'return', 'r' => 7, 'error' => true], $this->only('return'));
        $this->assertCount(1, $this->reported);
    }
}
