<?php

namespace Io\Live\Tests\Fixtures;

use Io\Live\Component;

/** Places a plotter until a click takes it off. */
#[Component(
    selector: 'test-studio',
    template: 'Studio.Template.php'
)]
final class Studio
{
    public bool $shown = true;

    public function hide(): void
    {
        $this->shown = false;
    }
}
