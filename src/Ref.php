<?php

namespace Io\Live;

use Attribute;

/**
 * A property of a component that stands for an element of its template: the element with `data-ref` and the
 * property's name. The circuit fills it before the first render; passed to Js, the function gets the element.
 *
 *     #[Ref]
 *     private ElementReference $keyboard;   // <svg data-ref="keyboard" data-live-ignore></svg>
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class Ref
{
}
