<?php

declare(strict_types=1);

namespace App\Services\Storage;

use RuntimeException;

/** A recording reads another's stored file that is no longer on the disk (SharedFiles::unshare()). */
final class SharedFileMissing extends RuntimeException {}
