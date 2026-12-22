<?php

declare(strict_types=1);

namespace App\Stt\Exceptions;

/**
 * The provider answered a temporary streaming key request without a key (CA-A9's Soniox fallback): the start waits a
 * moment and asks again, never an error the app shows.
 */
final class NoTemporaryKey extends SttException {}
