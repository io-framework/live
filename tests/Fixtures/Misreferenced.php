<?php

namespace Io\Live\Tests\Fixtures;

use Io\Live\{Component, Ref};

#[Component(
    selector: 'test-misreferenced',
    template: 'Misreferenced.Template.php'
)]
final class Misreferenced
{
    #[Ref]
    public string $chart = '';
}
