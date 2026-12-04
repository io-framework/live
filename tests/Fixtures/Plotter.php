<?php

namespace Io\Live\Tests\Fixtures;

use Io\Attributes\Inject;
use Io\Live\{Component, Connected, ElementReference, Js, Ref};

/** Starts a chart script on its canvas once a browser is there. */
#[Component(
    selector: 'test-plotter',
    template: 'Plotter.Template.php'
)]
final class Plotter
{
    #[Inject]
    private Js $js;

    #[Ref]
    private ElementReference $canvas;

    public int $starts = 0;

    #[Connected]
    private function start(): void
    {
        $this->starts++;
        $this->js->invokeVoid('chart.start', $this->canvas);
    }
}
