<?php

namespace App\Domain\Shops\Data;

use RuntimeException;

/** Wyjątek domenowy: znacznik `source_captured_at` wsadu jest starszy niż próg świeżości lub wybiega zbyt daleko w przyszłość. */
class StaleSourceSnapshotException extends RuntimeException {}
