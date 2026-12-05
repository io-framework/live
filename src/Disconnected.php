<?php

namespace Io\Live;

use Attribute;

/**
 * A method of a component that runs when the component leaves the page for good: its tab closed, the browser did not
 * come back in time after a lost connection, or a parent's template no longer places it. Only for a component whose
 * #[Connected] methods ran. A dropped connection the browser comes back on is not leaving. What the component started
 * outside its tab stops here:
 *
 *     #[Disconnected]
 *     private function stop(): void { $this->subscription?->cancel(); }
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Disconnected
{
}
