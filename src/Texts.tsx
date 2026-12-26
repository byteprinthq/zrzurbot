import { Button, Card, Dialog, Input, Select, Spinner, TextArea } from '@pterodactyl/sdk';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import { useId, useMemo, useRef, useState } from 'react';
import { clearTexts, getTexts, type Said, saveText, testText, type TextList } from './api';
import { languages } from './Limits';
import { Dot, Field, Problem, Sure, useWork } from './parts';
import { Markdown } from './RuleEditor';
import { useWords } from './words';
import { mark } from './mark';

/** Everything the bot says, in the administrator's own words, for each language. */
export default function Texts({ language: first }: { language: string }) {
    const { t } = useWords();
    const id = useId();
    const client = useQueryClient();
    const { busy, work } = useWork();
    const [language, setLanguage] = useState(first);
    const [search, setSearch] = useState('');
    const [open, setOpen] = useState<string | null>(null);
    const [said, setSaid] = useState<Said | null>(null);
    const [away, setAway] = useState(false);
    const { data, error, isFetching, refetch } = useQuery({ queryKey: ['zbot', 'texts', language], queryFn: () => getTexts(language), staleTime: 60_000, placeholderData: keepPreviousData });
    // The counts of the other languages are in each answer, so only the one just saved is written.
    const set = (next: TextList) => client.setQueryData(['zbot', 'texts', next.language], next);
    const wanted = search.trim().toLowerCase();
    const groups = useMemo(() => {
        const all = Object.entries(data?.groups ?? {});
        return wanted ? all.map(([group, texts]) => [group, texts.filter((one) => `${one.own ?? ''}\n${one.original}`.toLowerCase().includes(wanted))] as const).filter(([, texts]) => texts.length > 0) : all;
    }, [data, wanted]);
    const changed = data?.counts[data.language] ?? 0;

    return (
        <Card title={t('texts_title')} className='zbot-texts'>
            <p className='zbot:mb-4 zbot:max-w-2xl zbot:text-sm zbot:text-pretty zbot-quiet'>{t('texts_about')}</p>
            {error && !data ? (
                <Problem error={error} busy={isFetching} onAgain={() => void refetch()} />
            ) : !data ? (
                <Spinner centered />
            ) : (
                <>
                    <div className='zbot:mb-4 zbot:grid zbot:max-w-2xl zbot:gap-4 zbot:sm:grid-cols-2'>
                        <Field label={t('texts_language')} htmlFor={`${id}-language`}>
                            <Select id={`${id}-language`} value={language} onChange={(value) => setLanguage(String(value))} options={Object.entries(languages).map(([value, label]) => ({ value, label: data.counts[value] ? `${label} (${data.counts[value]})` : label, textLabel: label }))} searchPlaceholder={t('search')} />
                        </Field>
                        <Field label={t('texts_search')} htmlFor={`${id}-search`}>
                            <Input id={`${id}-search`} type='search' value={search} onChange={(event) => setSearch(event.target.value)} />
                        </Field>
                    </div>
                    {groups.length === 0 && <p className='zbot:text-sm'>{t('texts_none')}</p>}
                    {groups.map(([group, texts]) => {
                        const own = texts.filter((one) => one.own !== null).length;
                        const shown = open === group || wanted !== '';
                        return (
                            <div key={group} className='zbot:border-t zbot:border-border'>
                                <button type='button' className='zbot-fold' aria-expanded={shown} onClick={() => setOpen(open === group ? null : group)}>
                                    <span className='zbot:flex-1 zbot:font-medium'>{t(`texts_${group}`)}</span>
                                    <span className='zbot:text-xs zbot-quiet'>{own ? t('texts_changed', { count: own }) : texts.length}</span>
                                </button>
                                {shown && (
                                    <ul className='zbot-in zbot:mb-3'>
                                        {texts.map((one) => (
                                            <li key={one.name}>
                                                <button type='button' className='zbot-said' onClick={() => setSaid(one)}>
                                                    <Dot tone={one.own === null ? 'none' : 'good'} />
                                                    <span translate='no' dir={data.language === 'ar' ? 'rtl' : 'ltr'}>{one.own ?? one.original}</span>
                                                    <span className='zbot:text-xs zbot-quiet'>{one.own === null ? '' : t('texts_own')}</span>
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        );
                    })}
                    {changed > 0 && <div className='zbot:mt-4'><Button size='small' isSecondary onClick={() => setAway(true)}>{t('texts_clear', { language: languages[data.language as keyof typeof languages] })}</Button></div>}
                    {said && <Editor key={said.name} one={said} list={data} onSaved={set} onClose={() => setSaid(null)} />}
                    {away && (
                        <Sure
                            title={t('texts_clear', { language: languages[data.language as keyof typeof languages] })}
                            text={t('texts_clear_ask')}
                            yes={t('texts_back')}
                            busy={busy}
                            onClose={() => setAway(false)}
                            onYes={() => void work(async () => set(await clearTexts(data.language, false)), t('saved')).then((done) => { if (done) setAway(false); })}
                        />
                    )}
                </>
            )}
        </Card>
    );
}

function Editor({ one, list, onSaved, onClose }: { one: Said; list: TextList; onSaved: (next: TextList) => void; onClose: () => void }) {
    const { t, dir } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [text, setText] = useState(one.own ?? one.original);
    const [doing, setDoing] = useState('');
    const field = useRef<HTMLTextAreaElement>(null);
    const way = list.language === 'ar' ? 'rtl' : 'ltr';
    const filled = (text.trim() || one.original).replace(/:([a-z]+)/g, (all, name: string) => (one.parts.includes(name) ? list.samples[name] ?? all : all));
    const put = (part: string) => {
        const box = field.current;
        const [from, to] = box ? [box.selectionStart, box.selectionEnd] : [text.length, text.length];
        const next = `${text.slice(0, from)}:${part}${text.slice(to)}`;
        if (next.length > one.most) return;
        setText(next);
        window.requestAnimationFrame(() => { box?.focus(); box?.setSelectionRange(from + part.length + 1, from + part.length + 1); });
    };
    const run = (what: string, job: () => Promise<unknown>, said: string, close = false) => {
        setDoing(what);
        void work(job, said).then((done) => { if (done && close) onClose(); });
    };

    return (
        <Dialog open onClose={onClose} title={t('text_change')} preventExternalClose={busy} hideCloseIcon>
            <div dir={dir} ref={mark} className='zbot-dialog zbot-editor'>
                <div className='zbot:grid zbot:content-start zbot:gap-5'>
                    <Field label={t('text_own')} htmlFor={`${id}-text`} hint={t('text_length', { count: text.length, most: one.most })}>
                        {one.short ? (
                            <Input id={`${id}-text`} dir={way} maxLength={one.most} value={text} onChange={(event) => setText(event.target.value)} />
                        ) : (
                            <TextArea ref={field} id={`${id}-text`} dir={way} rows={5} maxLength={one.most} value={text} onChange={(event) => setText(event.target.value)} />
                        )}
                    </Field>
                    {one.parts.length > 0 && (
                        <div className='zbot:grid zbot:gap-2'>
                            <p className='zbot:text-xs zbot-quiet'>{t('text_parts')}</p>
                            <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                                {one.parts.map((part) => <button key={part} type='button' className='zbot-part' onClick={() => put(part)}>{t(`part_${part}`)}</button>)}
                            </div>
                        </div>
                    )}
                    <div className='zbot:grid zbot:justify-items-start zbot:gap-2'>
                        <p className='zbot:text-sm zbot:font-medium'>{t('text_original')}</p>
                        <p dir={way} className='zbot:text-sm zbot:whitespace-pre-wrap zbot:wrap-anywhere zbot-quiet'>{one.original}</p>
                        <Button size='small' isSecondary disabled={busy || text === one.original} onClick={() => setText(one.original)}>{t('texts_back')}</Button>
                    </div>
                </div>
                <div className='zbot:grid zbot:content-start zbot:justify-items-start zbot:gap-3'>
                    <figure className='zbot-preview zbot:w-full' translate='no' aria-label={t('preview')}>
                        <figcaption className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-sm zbot:font-semibold'>
                            {list.avatar && <img src={list.avatar} alt='' width={24} height={24} className='zbot:size-6 zbot:rounded-md zbot:object-cover' />}
                            <bdi>{list.bot}</bdi>
                        </figcaption>
                        <div dir={way} className='zbot:text-sm zbot:whitespace-pre-wrap zbot:wrap-anywhere'>{one.short ? filled : <Markdown text={filled} />}</div>
                    </figure>
                    <Button size='small' isSecondary isLoading={busy && doing === 'test'} disabled={busy || !list.me} onClick={() => run('test', () => testText(list.language, one.name, text), t('text_sent'))}>{t('text_test')}</Button>
                    {!list.me && <p className='zbot:text-xs zbot-quiet'>{t('text_nobody')}</p>}
                </div>
            </div>
            <Dialog.Footer>
                <Button isSecondary disabled={busy} onClick={onClose}>{t('cancel')}</Button>
                <Button isLoading={busy && doing === 'save'} disabled={busy || text === (one.own ?? one.original)} onClick={() => run('save', async () => onSaved(await saveText(list.language, one.name, text)), t('saved'), true)}>{t('save')}</Button>
            </Dialog.Footer>
        </Dialog>
    );
}
