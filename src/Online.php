<?php

namespace Io\Live;

use Attribute;

/**
 * A method of a component that runs when its browser comes back on a new connection after #[Offline] ran. What
 * #[Offline] paused starts again here; the component renders right after:
 *
 *     #[Online]
 *     private function resume(): void { $this->stream = $this->source->watch($this->receive(...)); }
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Online
{
}
