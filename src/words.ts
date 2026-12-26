import { http, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

type Texts = Record<string, string>;

const NAME = 'ext-zrzurbot::ui';

/** The panel's route for words knows two letters: "zh-Hans" is asked for as "zh". */
const load = async (language: string): Promise<Texts> => {
    try {
        const { data } = await http.get<Record<string, Record<string, Texts>>>('/locales/locale.json', { params: { locale: language, namespace: NAME } });
        return data[language]?.[NAME] ?? {};
    } catch {
        return {};
    }
};

const fill = (texts: Texts | undefined, key: string, values: Record<string, string | number> = {}): string =>
    texts ? (texts[key] ?? key).replace(/\{\{([\w.-]+)\}\}/g, (all, name: string) => (name in values ? String(values[name]) : all)) : '';

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 * In any language but English the panel asks for "ar+en", which its own route refuses, and then shows the keys. So the words are fetched here, one language at a time.
 */
export function useWords() {
    const { t, locale, ready } = useExtensionTranslation('ui');
    const missing = t('title') === 'title';
    const language = locale.toLowerCase().slice(0, 2);
    const { data } = useQuery({
        queryKey: ['ext', 'zrzurbot', 'words', language],
        queryFn: async () => {
            const all = { ...(await load('en')), ...(language === 'en' ? {} : await load(language)) };
            if (!all.title) throw new Error('No words');
            return all;
        },
        // Not before the panel has tried: until then nothing is said rather than the names of the words.
        enabled: ready && missing,
        // Until they are here the page waits. It never shows the names of the words.
        retry: true,
        retryDelay: 2500,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const dir = ['ar', 'he', 'fa', 'ur'].includes(language) ? ('rtl' as const) : ('ltr' as const);
    return { locale, dir, ready: !missing || !!data, t: missing ? (key: string, values?: Record<string, string | number>) => fill(data, key, values) : t };
}

const steps: [Intl.RelativeTimeFormatUnit, number][] = [['year', 31_536_000], ['month', 2_592_000], ['day', 86_400], ['hour', 3600], ['minute', 60], ['second', 1]];

/** "3 hours ago" in the language of the reader; the panel's own helper only knows English. */
export function ago(date: string, locale: string): string {
    const seconds = Math.min(0, (Date.parse(date) - Date.now()) / 1000);
    const [unit, size] = steps.find(([, size]) => -seconds >= size) ?? ['second', 1];
    return new Intl.RelativeTimeFormat(locale, { numeric: 'auto' }).format(Math.round(seconds / size), unit);
}

/** "5 minutes" in the language of the reader. */
export function span(seconds: number, locale: string): string {
    const [value, unit] = seconds % 3600 === 0 ? [seconds / 3600, 'hour'] : seconds % 60 === 0 ? [seconds / 60, 'minute'] : [seconds, 'second'];
    return new Intl.NumberFormat(locale, { style: 'unit', unit: unit as string, unitDisplay: 'long' }).format(value as number);
}
