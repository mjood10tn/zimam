<?php

namespace App\Agent\Exceptions;

use Filament\Support\Exceptions\Halt;

/**
 * A command was sent and no answer came back, so the agent may have it or
 * not. A plain Halt says less: that nothing was tried. The pages handle both
 * alike.
 */
final class NoAnswer extends Halt {}
