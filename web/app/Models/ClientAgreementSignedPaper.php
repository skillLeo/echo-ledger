<?php

declare(strict_types=1);

namespace App\Models;

/**
 * The PDF of one version of an agreement that both sides signed, with both signatures in it. As the one of an agreed page it is made
 * once, never changed, and goes only with its agreement.
 */
class ClientAgreementSignedPaper extends ClientAgreementPaper
{
    protected $table = 'client_agreement_signed_papers';
}
