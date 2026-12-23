<?php

declare(strict_types=1);

namespace App\Services\Views;

use App\Services\Usage\UnusableAnswer;

/** The answer for a chunk of lines hit the output limit: billed, then the chunk is split in two and sent again. */
final class TooLongForOneRequest extends UnusableAnswer {}
