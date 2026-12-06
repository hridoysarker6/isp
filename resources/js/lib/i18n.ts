import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';

const BN_DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];

/** Turns 0-9 into Bangla digits when the ISP chose Bangla numerals; leaves everything else alone. */
export function localizeDigits(text: string | number, numerals: string): string {
    const s = String(text);
    return numerals === 'bn' ? s.replace(/[0-9]/g, (d) => BN_DIGITS[Number(d)]) : s;
}

/**
 * The page's translator. English text is the key (like Laravel's JSON files); a missing entry shows the
 * English text. ":name" style placeholders are filled from `vars`.
 */
export function useI18n() {
    const page = usePage<SharedData>();
    const numerals = () => String(page.props.numerals ?? 'en');

    const t = (text: string, vars: Record<string, string | number> = {}): string => {
        const translated = (page.props.translations as Record<string, string> | undefined)?.[text];
        // Bangla sentences are written with 0-9 and shown in the digits the ISP chose; the English fallback is left alone.
        let out = translated === undefined ? text : localizeDigits(translated, numerals());
        for (const [k, v] of Object.entries(vars)) {
            out = out.replace(`:${k}`, String(v));
        }
        return out;
    };

    /** A number in the ISP's chosen digits. */
    const n = (value: string | number): string => localizeDigits(value, numerals());

    /** A UTC timestamp from the server ("2026-12-06 08:00:00") shown in the ISP's timezone. */
    const dateTime = (utc: string | null | undefined): string => {
        if (!utc) return '';
        const d = new Date(utc.replace(' ', 'T') + 'Z');
        if (Number.isNaN(d.getTime())) return utc;
        const text = new Intl.DateTimeFormat(page.props.locale === 'bn' ? 'bn-BD' : 'en-GB', {
            timeZone: String(page.props.timezone ?? 'Asia/Dhaka'),
            dateStyle: 'medium',
            timeStyle: 'short',
        }).format(d);
        // the browser picks digits by language; the ISP's numeral setting decides
        const latin = text.replace(/[০-৯]/g, (c) => String(BN_DIGITS.indexOf(c)));
        return localizeDigits(latin, numerals());
    };

    return { t, n, dateTime };
}
