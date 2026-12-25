<?php

namespace App\Stt;

/**
 * The model names an engine closed, and the ones that answer for them. A closed name can still come from a saved setting
 * or an older settings file, so every such name is read through here.
 */
final class EngineNames
{
    /**
     * Universal-3.5 Pro closes on 2027-03-01 and is then answered by AssemblyAI-STT-3.7 (docs, 2026-12-25:
     * pre-recorded-audio/select-the-speech-model).
     */
    private const RENAMED = ['universal-3-5-pro' => 'assemblyai-stt-3-7'];

    public static function current(string $name): string
    {
        return self::RENAMED[$name] ?? $name;
    }

    /**
     * The list with every closed name replaced, in its order and each name once.
     *
     * @return list<string>
     */
    public static function currentList(mixed $names): array
    {
        $names = array_filter(is_array($names) ? $names : [], fn (mixed $name): bool => is_string($name) && trim($name) !== '');

        return array_values(array_unique(array_map(fn (string $name): string => self::current(trim($name)), $names)));
    }
}
