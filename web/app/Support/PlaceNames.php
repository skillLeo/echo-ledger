<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use App\Services\InterfaceFlags;

/**
 * The name of the place that holds the projects, per person: "People & projects" where the `md_people` interface flag
 * is on, "Projects" everywhere else. Every page asks here (PlaceNamesTest finds one that writes the name itself). Only
 * words change: the addresses, the tables, the API and a single project ("New project", "All projects") stay.
 *
 * Off, a line is lang/ur.json's as before. The new lines' Urdu and Arabic stand here until the language files have
 * them; from then on the language file's own words are shown.
 */
final class PlaceNames
{
    /**
     * Every line that says the place's name: today's, the new one, and the new one's Urdu and Arabic
     * (needs_native_check: no native reader has seen these two yet).
     *
     * @var array<string, array{off: string, on: string, ur: string, ar: string}>
     */
    public const LINES = [
        'name' => [
            'off' => 'Projects',
            'on' => 'People & projects',
            'ur' => 'لوگ اور پروجیکٹ',
            'ar' => 'الأشخاص والمشاريع',
        ],
        'keys' => [
            'off' => 'Library, Projects, Assistant, Ask, Activity, Settings',
            'on' => 'Library, People & projects, Assistant, Ask, Activity, Settings',
            'ur' => 'لائبریری، لوگ اور پروجیکٹ، اسسٹنٹ، پوچھیں، سرگرمی، ترتیبات',
            'ar' => 'المكتبة، الأشخاص والمشاريع، المساعد، اسأل، النشاط، الإعدادات',
        ],
        'archived' => [
            'off' => '“:name” and its subfolders are under Archived, at the end of Projects.',
            'on' => '“:name” and its subfolders are under Archived, at the end of People & projects.',
            'ur' => '“:name” اور اس کے ذیلی فولڈر اب لوگ اور پروجیکٹ کے آخر میں آرکائیو شدہ میں ہیں۔',
            'ar' => '«:name» ومجلداته الفرعية الآن ضمن المؤرشف، في آخر الأشخاص والمشاريع.',
        ],
        'restores' => [
            'off' => 'It goes back to Projects with its folders.',
            'on' => 'It goes back to People & projects with its folders.',
            'ur' => 'یہ اپنے فولڈرز کے ساتھ لوگ اور پروجیکٹ میں واپس چلا جائے گا۔',
            'ar' => 'سيعود مع مجلداته إلى الأشخاص والمشاريع.',
        ],
        'archives' => [
            'off' => 'It leaves Projects with its folders, and nothing in it changes. Its recordings stay in the Library.',
            'on' => 'It leaves People & projects with its folders, and nothing in it changes. Its recordings stay in the Library.',
            'ur' => 'یہ اپنے فولڈرز کے ساتھ لوگ اور پروجیکٹ سے ہٹ جائے گا، اور اس میں کچھ نہیں بدلے گا۔ اس کی ریکارڈنگز لائبریری میں رہیں گی۔',
            'ar' => 'سيُزال مع مجلداته من الأشخاص والمشاريع، ولن يتغير شيء فيه. وتبقى تسجيلاته في المكتبة.',
        ],
    ];

    /** Whether [$user] (the signed-in person when null) sees the new name. */
    public static function isNew(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user instanceof User && app(InterfaceFlags::class)->active(InterfaceFlags::MD_PEOPLE, $user);
    }

    /** The English line [$id] as the flag says, for lists that are written in English in every language. */
    public static function key(string $id, ?User $user = null): string
    {
        return self::LINES[$id][self::isNew($user) ? 'on' : 'off'];
    }

    /**
     * The line [$id] as the flag says, in the console's language.
     *
     * @param  array<string, mixed>  $replace
     */
    public static function t(string $id, array $replace = [], ?User $user = null): string
    {
        $line = self::key($id, $user);
        if ($line === self::LINES[$id]['on'] && ! trans()->hasForLocale($line)) {
            $line = self::LINES[$id][app()->getLocale()] ?? $line;
        }

        return __($line, $replace);
    }

    /** The name where only one word fits (the rail, the phone's bar): "People", or "Projects" while the flag is off. */
    public static function short(?User $user = null): string
    {
        if (! self::isNew($user)) {
            return __('Projects');
        }

        return app()->getLocale() === 'ar' && ! trans()->hasForLocale('People') ? 'الأشخاص' : __('People');
    }

    /**
     * A piece of the user guide (its text, or a heading in English or Urdu) as the flag says. The guide is one file for
     * everybody, so it keeps today's name and gets the new one here, for the people who see it.
     */
    public static function guide(string $text, ?User $user = null): string
    {
        return self::isNew($user) ? (string) preg_replace(['/\bProjects\b/', '/پروجیکٹس/u'], [self::LINES['name']['on'], self::LINES['name']['ur']], $text) : $text;
    }
}
