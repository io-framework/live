<?php

namespace Io\Live;

use JsonSerializable;

/**
 * An element of a component's template, the one with `data-ref="$name"` that is the component's own (not a child
 * component's). Js passes it as the element itself: `$js->invokeVoid('keys.show', $this->keyboard, $notes)` calls
 * `keys.show(element, notes)`. A #[Ref] property of the component holds it.
 */
final readonly class ElementReference implements JsonSerializable
{
    /** @internal The circuit makes it for a #[Ref] property */
    public function __construct(
        /** The component's ID in its tab */
        public string $component,
        /** What the element's `data-ref` says */
        public string $name,
    ) {
    }

    /** @return array{'$liveRef': array{string, string}} How it travels: the browser finds the element by it */
    public function jsonSerialize(): array
    {
        return ['$liveRef' => [$this->component, $this->name]];
    }
}
