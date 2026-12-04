<?php

namespace Io\Live;

use Attribute;

/**
 * A method of a component that runs when the component comes onto a page with a browser: on connecting, after a
 * lost connection that started over, or when a parent's template places it. Not during the page's first render,
 * which has no browser. What it hands Js with invokeVoid() runs once the component's render is on the page, so a
 * script can start on its #[Ref] elements here:
 *
 *     #[Connected]
 *     private function start(): void { $this->js->invokeVoid('app.chart.start', $this->chart, $this->points); }
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Connected
{
}
