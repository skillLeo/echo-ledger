// Where a person can be: every country with the clock of its main city, and the countries where it is not the same time
// everywhere, with a city for each clock. Made from the time zone table of the system (tz 2026); the names of the
// countries come from the system in the window's language. No country is ever taken for granted: the person picks it.
import { fold, type Where } from "./data";
import type { PeopleLang, Words } from "./words";

const AREAS: Record<string, string> = {
  Africa: "AO Luanda, BF Ouagadougou, BI Bujumbura, BJ Porto-Novo, BW Gaborone, CD Kinshasa, CF Bangui, CG Brazzaville, CI Abidjan, CM Douala, DJ Djibouti, DZ Algiers, EG Cairo, EH El_Aaiun, ER Asmara, ET Addis_Ababa, GA Libreville, GH Accra, GM Banjul, GN Conakry, GQ Malabo, GW Bissau, KE Nairobi, LR Monrovia, LS Maseru, LY Tripoli, MA Casablanca, ML Bamako, MR Nouakchott, MW Blantyre, MZ Maputo, NA Windhoek, NE Niamey, NG Lagos, RW Kigali, SD Khartoum, SL Freetown, SN Dakar, SO Mogadishu, SS Juba, ST Sao_Tome, SZ Mbabane, TD Ndjamena, TG Lome, TN Tunis, TZ Dar_es_Salaam, UG Kampala, ZA Johannesburg, ZM Lusaka, ZW Harare",
  America: "AG Antigua, AI Anguilla, AR Argentina/Buenos_Aires, AW Aruba, BB Barbados, BL St_Barthelemy, BO La_Paz, BQ Kralendijk, BR Sao_Paulo, BS Nassau, BZ Belize, CA Toronto, CL Santiago, CO Bogota, CR Costa_Rica, CU Havana, CW Curacao, DM Dominica, DO Santo_Domingo, EC Guayaquil, GD Grenada, GF Cayenne, GL Nuuk, GP Guadeloupe, GT Guatemala, GY Guyana, HN Tegucigalpa, HT Port-au-Prince, JM Jamaica, KN St_Kitts, KY Cayman, LC St_Lucia, MF Marigot, MQ Martinique, MS Montserrat, MX Mexico_City, NI Managua, PA Panama, PE Lima, PM Miquelon, PR Puerto_Rico, PY Asuncion, SR Paramaribo, SV El_Salvador, SX Lower_Princes, TC Grand_Turk, TT Port_of_Spain, US New_York, UY Montevideo, VC St_Vincent, VE Caracas, VG Tortola, VI St_Thomas",
  Arctic: "SJ Longyearbyen",
  Asia: "AE Dubai, AF Kabul, AM Yerevan, AZ Baku, BD Dhaka, BH Bahrain, BN Brunei, BT Thimphu, CN Shanghai, CY Nicosia, GE Tbilisi, HK Hong_Kong, ID Jakarta, IL Jerusalem, IN Kolkata, IQ Baghdad, IR Tehran, JO Amman, JP Tokyo, KG Bishkek, KH Phnom_Penh, KP Pyongyang, KR Seoul, KW Kuwait, KZ Almaty, LA Vientiane, LB Beirut, LK Colombo, MM Yangon, MN Ulaanbaatar, MO Macau, MY Kuala_Lumpur, NP Kathmandu, OM Muscat, PH Manila, PK Karachi, PS Gaza, QA Qatar, SA Riyadh, SG Singapore, SY Damascus, TH Bangkok, TJ Dushanbe, TL Dili, TM Ashgabat, TW Taipei, UZ Samarkand, VN Ho_Chi_Minh, YE Aden",
  Atlantic: "BM Bermuda, CV Cape_Verde, FK Stanley, FO Faroe, IS Reykjavik, SH St_Helena",
  Australia: "AU Sydney",
  Europe: "AD Andorra, AL Tirane, AT Vienna, AX Mariehamn, BA Sarajevo, BE Brussels, BG Sofia, BY Minsk, CH Zurich, CZ Prague, DE Berlin, DK Copenhagen, EE Tallinn, ES Madrid, FI Helsinki, FR Paris, GB London, GG Guernsey, GI Gibraltar, GR Athens, HR Zagreb, HU Budapest, IE Dublin, IM Isle_of_Man, IT Rome, JE Jersey, LI Vaduz, LT Vilnius, LU Luxembourg, LV Riga, MC Monaco, MD Chisinau, ME Podgorica, MK Skopje, MT Malta, NL Amsterdam, NO Oslo, PL Warsaw, PT Lisbon, RO Bucharest, RS Belgrade, RU Moscow, SE Stockholm, SI Ljubljana, SK Bratislava, SM San_Marino, TR Istanbul, UA Kyiv, VA Vatican",
  Indian: "CC Cocos, CX Christmas, KM Comoro, MG Antananarivo, MU Mauritius, MV Maldives, RE Reunion, SC Mahe, YT Mayotte",
  Pacific: "AS Pago_Pago, CK Rarotonga, FJ Fiji, FM Pohnpei, GU Guam, KI Tarawa, MH Majuro, MP Saipan, NC Noumea, NF Norfolk, NR Nauru, NU Niue, NZ Auckland, PF Tahiti, PG Port_Moresby, PN Pitcairn, PW Palau, SB Guadalcanal, TK Fakaofo, TO Tongatapu, TV Funafuti, VU Efate, WF Wallis, WS Apia",
};

/** Country (two letters) → the clock of its main city. */
export const COUNTRIES: Readonly<Record<string, string>> = Object.fromEntries(
  Object.entries(AREAS).flatMap(([area, list]) => list.split(", ").map((entry) => [entry.slice(0, 2), `${area}/${entry.slice(3)}`])),
);

type City = readonly [tz: string, en: string, ar: string, ur: string];

/** Countries with several clocks: one well-known city for each, from east to west or the largest first. */
export const CLOCKS: Readonly<Record<string, readonly City[]>> = {
  US: [
    ["America/New_York", "New York", "نيويورك", "نیویارک"], ["America/Chicago", "Chicago", "شيكاغو", "شکاگو"], ["America/Denver", "Denver", "دنفر", "ڈینور"],
    ["America/Phoenix", "Phoenix", "فينيكس", "فینکس"], ["America/Los_Angeles", "Los Angeles", "لوس أنجلوس", "لاس اینجلس"], ["America/Anchorage", "Anchorage", "أنكوراج", "اینکرج"], ["Pacific/Honolulu", "Honolulu", "هونولولو", "ہونولولو"],
  ],
  CA: [
    ["America/Toronto", "Toronto", "تورونتو", "ٹورنٹو"], ["America/St_Johns", "St. John’s", "سانت جونز", "سینٹ جونز"], ["America/Halifax", "Halifax", "هاليفاكس", "ہیلی فیکس"], ["America/Winnipeg", "Winnipeg", "وينيبيغ", "ونی پیگ"],
    ["America/Regina", "Regina", "ريجاينا", "ریجائنا"], ["America/Edmonton", "Calgary, Edmonton", "كالغاري، إدمونتون", "کیلگری، ایڈمنٹن"], ["America/Vancouver", "Vancouver", "فانكوفر", "وینکوور"],
  ],
  AU: [
    ["Australia/Sydney", "Sydney, Melbourne", "سيدني، ملبورن", "سڈنی، میلبورن"], ["Australia/Brisbane", "Brisbane", "بريزبن", "برسبین"], ["Australia/Adelaide", "Adelaide", "أديلايد", "ایڈیلیڈ"],
    ["Australia/Darwin", "Darwin", "داروين", "ڈارون"], ["Australia/Perth", "Perth", "بيرث", "پرتھ"],
  ],
  BR: [["America/Sao_Paulo", "São Paulo", "ساو باولو", "ساؤ پالو"], ["America/Manaus", "Manaus", "ماناوس", "ماناؤس"], ["America/Rio_Branco", "Rio Branco", "ريو برانكو", "ریو برانکو"]],
  CD: [["Africa/Kinshasa", "Kinshasa", "كينشاسا", "کنشاسا"], ["Africa/Lubumbashi", "Lubumbashi", "لوبومباشي", "لوبومباشی"]],
  CL: [["America/Santiago", "Santiago", "سانتياغو", "سانتیاگو"], ["America/Punta_Arenas", "Punta Arenas", "بونتا أريناس", "پونتا اریناس"]],
  ES: [["Europe/Madrid", "Madrid", "مدريد", "میڈرڈ"], ["Atlantic/Canary", "Las Palmas", "لاس بالماس", "لاس پالماس"]],
  ID: [["Asia/Jakarta", "Jakarta", "جاكرتا", "جکارتہ"], ["Asia/Makassar", "Bali, Makassar", "بالي، ماكاسار", "بالی، مکاسر"], ["Asia/Jayapura", "Jayapura", "جايابورا", "جایاپورہ"]],
  MX: [["America/Mexico_City", "Mexico City", "مكسيكو سيتي", "میکسیکو سٹی"], ["America/Cancun", "Cancún", "كانكون", "کینکون"], ["America/Mazatlan", "Mazatlán", "مازاتلان", "مازاتلان"], ["America/Tijuana", "Tijuana", "تيخوانا", "تیخوانا"]],
  PT: [["Europe/Lisbon", "Lisbon", "لشبونة", "لزبن"], ["Atlantic/Azores", "Ponta Delgada", "بونتا ديلغادا", "پونتا دلگادا"]],
  RU: [
    ["Europe/Moscow", "Moscow", "موسكو", "ماسکو"], ["Europe/Kaliningrad", "Kaliningrad", "كالينينغراد", "کیلننگراڈ"], ["Europe/Samara", "Samara", "سامارا", "سمارا"], ["Asia/Yekaterinburg", "Yekaterinburg", "يكاترينبورغ", "یکاترنبرگ"],
    ["Asia/Omsk", "Omsk", "أومسك", "اومسک"], ["Asia/Novosibirsk", "Novosibirsk", "نوفوسيبيرسك", "نووسیبرسک"], ["Asia/Irkutsk", "Irkutsk", "إيركوتسك", "ارکتسک"], ["Asia/Yakutsk", "Yakutsk", "ياكوتسك", "یاکوتسک"],
    ["Asia/Vladivostok", "Vladivostok", "فلاديفوستوك", "ولادی ووستوک"], ["Asia/Magadan", "Magadan", "ماغادان", "ماگادان"], ["Asia/Kamchatka", "Petropavlovsk", "بتروبافلوفسك", "پیٹروپاولووسک"],
  ],
};

/** What people also type for a country. */
const ALSO: Record<string, string> = { AE: "uae emirates", CD: "drc", GB: "uk england scotland wales britain", KR: "korea", SA: "ksa", US: "usa america" };

const names: Partial<Record<PeopleLang, Intl.DisplayNames>> = {};
/** "Pakistan", in the window's language; the two letters when the system has no name. */
export function countryName(country: string, lang: PeopleLang): string {
  try {
    return (names[lang] ??= new Intl.DisplayNames(lang, { type: "region" })).of(country) ?? country;
  } catch {
    return country;
  }
}

/** "Karachi, Pakistan", or only the country. */
export const placeName = (where: Where, words: Words): string => {
  const country = countryName(where.country, words.lang);
  return where.city ? words.w("cityCountry", { city: where.city, country }) : country;
};

export interface CountryRow { country: string; name: string }

/** The countries whose name, English name or short form begins with what was typed, then those that hold it. */
export function findCountries(query: string, lang: PeopleLang): CountryRow[] {
  const q = fold(query.trim());
  if (!q) return [];
  const rank = ({ country, name }: CountryRow) => {
    const all = [name, countryName(country, "en"), ALSO[country] ?? ""].map(fold);
    if (all.some((n) => n === q || (n === fold(ALSO[country] ?? "") && n.split(" ").includes(q)))) return 0;
    if (country.toLocaleLowerCase() === q || all.some((n) => n.startsWith(q))) return 1;
    return all.some((n) => n.split(/[\s-]+/).some((word) => word.startsWith(q))) ? 2 : all.some((n) => n.includes(q)) ? 3 : 4;
  };
  const sort = new Intl.Collator(lang);
  return Object.keys(COUNTRIES).map((country) => ({ country, name: countryName(country, lang) })).map((row) => ({ row, at: rank(row) }))
    .filter(({ at }) => at < 4).sort((a, b) => a.at - b.at || sort.compare(a.row.name, b.row.name)).map(({ row }) => row);
}

/** The country's clocks to choose from; one clock needs no question. */
export function clocksOf(country: string, lang: PeopleLang): { tz: string; city: string }[] {
  const at = { en: 1, ar: 2, ur: 3 } as const;
  return (CLOCKS[country] ?? []).map((city) => ({ tz: city[0], city: city[at[lang]] }));
}
