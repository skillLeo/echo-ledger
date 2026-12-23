import fs from 'node:fs';
import path from 'node:path';

const catalogue: Record<string, string> = JSON.parse(fs.readFileSync(path.resolve(import.meta.dirname, '../../../lang/ur.json'), 'utf8'));

/** The app's own words for [english] in [language] (lang/ur.json), so one test reads both languages. */
export function say(language: string, english: string): string {
    return language === 'ur' ? (catalogue[english] ?? english) : english;
}

/** A pattern matching [english] or its Urdu, for buttons and headings. */
export function words(language: string, english: string): RegExp {
    const text = say(language, english).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

    return new RegExp(text);
}
