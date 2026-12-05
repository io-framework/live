<?php

namespace Io\Live\Tests\Fixtures;

use Io\Attributes\Inject;
use Io\Live\{Component, Connected, Disconnected, ElementReference, Js, Offline, Online, Ref};

/** Starts a chart script on its canvas once a browser is there, and counts how often it went offline, came back and left. */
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

    public int $pauses = 0;

    public int $resumes = 0;

    #[Connected]
    private function start(): void
    {
        $this->starts++;
        $this->js->invokeVoid('chart.start', $this->canvas);
    }

    #[Offline]
    private function pause(): void
    {
        $this->pauses++;
    }

    #[Online]
    private function resume(): void
    {
        $this->resumes++;
        $this->js->invokeVoid('chart.resume', $this->canvas);
    }

    /** Every plotter that left its page, of all tests */
    public static int $stops = 0;

    #[Disconnected]
    private function stop(): void
    {
        self::$stops++;
    }
}
