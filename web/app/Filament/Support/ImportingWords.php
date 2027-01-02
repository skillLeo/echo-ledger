<?php

declare(strict_types=1);

namespace App\Filament\Support;

/**
 * The words of a file on its way, in the console's language, for the scripts that draw it (filament.v2.importing-script,
 * filament.v2.on-the-way-script): the computer app's own sentences where they are true in a browser. Where they are not,
 * others: a page cannot keep a file safe or send it by itself once its tab is closed, so it says what is at the server
 * and that the same file has to be chosen again.
 */
final class ImportingWords
{
    /** @return array<string, string> */
    public static function all(): array
    {
        return [
            ...self::ready(),
            'importing' => __('Importing'),
            'notUploaded' => __('Not uploaded'),
            'chosen' => __('Ready to upload'),
            'queued' => __('Waiting to upload'),
            'hashing' => __('Checking the file…'),
            'hashingPart' => __('Checking the file… :percent%'),
            'starting' => __('Uploading…'),
            'uploading' => __('Uploading… :percent%'),
            'checking' => __('Checking upload…'),
            'sent' => __('Uploaded'),
            'sentPage' => __('Uploaded. The transcript is on its way.'),
            'offline' => __('No internet. It tries again by itself.'),
            'noAnswer' => __('The server doesn\'t answer, so the upload stopped. What is uploaded is kept.'),
            'interrupted' => __('Upload interrupted.'),
            'interruptedAt' => __('Upload interrupted at :percent%. What is uploaded is kept.'),
            'chooseAgain' => __('Upload interrupted. Choose the same file again.'),
            'chooseAgainAt' => __('Upload interrupted at :percent%. Choose the same file again and it goes on from there.'),
            'part' => __(':percent% uploaded'),
            'unreadable' => __('This file can\'t be read any more. Choose it again.'),
            'limit' => __('This month\'s transcription limit was reached.'),
            'keepOpen' => __('Keep this tab open until everything is uploaded.'),
            'mayClose' => __('You can close this tab. The rest goes on by itself.'),
            'progress' => __('Upload of :title'),
            'isReady' => __('The transcript is ready'),
            'cancel' => __('Cancel'),
            'remove' => __('Remove'),
            'again' => __('Try again'),
            'choose' => __('Choose file'),
            'different' => __(':size · A different file, so it is uploaded as a new one.'),
            'all' => __('Show all'),
            'less' => __('Show less'),
            'upload' => __('Upload :files'),
        ];
    }

    /** @return array<string, string> When it will be ready. */
    public static function ready(): array
    {
        return [
            'readyIn' => __('Ready in about :time'),
            'long' => __('Taking longer than usual'),
            'minutes' => __(':n min'),
            'hours' => __(':n h'),
        ];
    }
}
