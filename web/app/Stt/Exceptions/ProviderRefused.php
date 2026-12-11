<?php

declare(strict_types=1);

namespace App\Stt\Exceptions;

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

/**
 * The engine refused a streaming token for a reason only the admin can fix (ADM-01: no credit, a key it does not
 * accept). A RequestException, so it is answered as any refused token request (502 provider_error), but its message
 * names the kind and the status only: the engine's own words stay out of the log.
 */
final class ProviderRefused extends RequestException
{
    public function __construct(Response $response, public readonly string $kind)
    {
        parent::__construct($response);
    }

    protected function prepareMessage(Response $response): string
    {
        return 'The speech provider refused the streaming token request ('.$this->kind.', HTTP '.$response->status().').';
    }
}
