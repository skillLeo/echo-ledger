<?php

declare(strict_types=1);

namespace App\Services\Madad\Sending;

/** How the owner of a page after a call sends its link to one person. */
enum How: string
{
    /** WhatsApp opens with the message; the owner presses Send there, and nobody here can see whether they did. */
    case WhatsApp = 'whatsapp';
    /** An email from our own address, in the owner's name. */
    case Email = 'email';
    /** The owner copies or shares the link. */
    case Link = 'link';
}
