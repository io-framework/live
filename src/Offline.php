<?php

namespace Io\Live;

use Attribute;

/**
 * A method of a component that runs when its browser's connection drops. The tab may come back on a new
 * connection within a while: the component keeps its state, and its #[Online] methods run then. Only for a
 * component whose #[Connected] methods ran. What the component keeps busy for its browser pauses here, such as
 * a stream another service sends while someone watches:
 *
 *     #[Offline]
 *     private function pause(): void { $this->stream?->close(); }
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Offline
{
}
