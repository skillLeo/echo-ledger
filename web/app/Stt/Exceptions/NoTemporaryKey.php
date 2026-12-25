<?php

declare(strict_types=1);

namespace App\Stt\Exceptions;

/**
 * The provider answered a temporary streaming key request without a key (cut, empty, or with something else in its
 * place). In AssemblyAI's place (CA-A9's Soniox fallback) the start waits a moment and asks again, never an error the
 * app shows; otherwise the app hears `502 provider_error`, as when the provider refuses.
 */
final class NoTemporaryKey extends SttException {}
