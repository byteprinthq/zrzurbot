import { Button, Checkbox, Dialog, Input, Select, Switch } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useEffect, useId, useState } from 'react';
import { type Choices, findServers, type MessageRule, type Named, type RuleBody, rulesApi } from './api';
import { options } from './Limits';
import { Field, useWork } from './parts';
import { useWords } from './words';
import { mark } from './mark';

export interface Editing {
    rule: MessageRule | null;
    events?: string[];
    name?: string;
}

interface Props extends Editing {
    /** Only for the page of one server. */
    server?: string;
    groups: Record<string, string[]>;
    choices?: Choices;
    channels: Named[];
    roles?: Named[];
    onSaved: () => void;
    onClose: () => void;
}

const zone = () => Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';

const start = (rule: MessageRule | null, events: string[], name: string, channel: string | null): RuleBody => ({
    name: rule?.name ?? name, enabled: rule?.enabled ?? true, events: rule?.events ?? events, channel: rule?.channel ?? channel,
    use_webhook: rule?.use_webhook ?? false, webhook: '', mention: rule?.mention ?? '', quiet_from: rule?.quiet_from ?? null, quiet_to: rule?.quiet_to ?? null,
    timezone: rule?.timezone && rule.timezone !== 'UTC' ? rule.timezone : zone(), bundle: rule?.bundle ?? true, text: rule?.text ?? '',
    scope: { servers: rule?.scope.servers.map((one) => one.id) ?? [], eggs: rule?.scope.eggs ?? [], nodes: rule?.scope.nodes ?? [] },
});

/** A message as Zrzur shows it: bold, mentions, times and links. Text only, never markup from outside. */
export function Markdown({ text }: { text: string }) {
    const { locale } = useWords();
    const clean = text.replaceAll('\u200B', '').replace(/\\([\\`*_~|>#[\]()])/g, '$1');
    const parts = clean.split(/(\*\*[^*]+\*\*|<t:\d+:t>|\[[^\]]+\]\([^)]+\)|<%[0-9A-Z]{26}>|@everyone)/g);
    return (
        <>
            {parts.map((part, at) => {
                const time = part.match(/^<t:(\d+):t>$/);
                const link = part.match(/^\[([^\]]+)\]\(/);
                if (time) return <span key={at} className='zbot-mention'>{new Intl.DateTimeFormat(locale, { timeStyle: 'short' }).format(Number(time[1]) * 1000)}</span>;
                if (link) return <span key={at} className='zbot-link'>{link[1]}</span>;
                if (part === '@everyone' || part.startsWith('<%')) return <span key={at} className='zbot-mention'>{part.startsWith('<%') ? '@' : part}</span>;
                if (part.startsWith('**')) return <strong key={at}>{part.slice(2, -2)}</strong>;
                return part;
            })}
        </>
    );
}

export default function RuleEditor({ rule, events = [], name = '', server, groups, choices, channels, roles = [], onSaved, onClose }: Props) {
    const { t, dir } = useWords();
    const id = useId();
    const api = rulesApi(server);
    const { busy, work } = useWork();
    const [now, setNow] = useState<RuleBody>(() => start(rule, events, name, channels.length === 1 ? channels[0].id : null));
    const [sample, setSample] = useState('');
    const [search, setSearch] = useState('');
    const [chosen, setChosen] = useState<Named[]>(rule?.scope.servers ?? []);
    const found = useQuery({ queryKey: ['zbot', 'servers', search], queryFn: () => findServers(search), enabled: !server, placeholderData: (before) => before });
    const event = now.events.includes(sample) ? sample : now.events[0];
    const [typed, setTyped] = useState(now.text ?? '');
    useEffect(() => {
        const wait = setTimeout(() => setTyped(now.text ?? ''), 400);
        return () => clearTimeout(wait);
    }, [now.text]);
    const preview = useQuery({ queryKey: ['zbot', 'preview', server, event, typed, now.mention], queryFn: () => api.preview({ event: event as string, text: typed, mention: now.mention }), enabled: !!event, placeholderData: (before) => before, staleTime: 30_000 });
    const set = (part: Partial<RuleBody>) => setNow((before) => ({ ...before, ...part }));
    const toggle = (list: string[], on: boolean) => set({ events: on ? [...new Set([...now.events, ...list])] : now.events.filter((one) => !list.includes(one)) });
    const serverList = [...chosen, ...(found.data ?? []).filter((one) => !chosen.some((other) => other.id === one.id))];
    const ready = now.name.trim() !== '' && now.events.length > 0 && (now.use_webhook ? now.webhook.trim() !== '' || !!rule?.use_webhook : !!now.channel) && !now.quiet_from === !now.quiet_to;
    const save = () => work(async () => {
        await (rule ? api.update(rule.id, now) : api.create(now));
        onSaved();
    }, t('saved')).then((good) => good && onClose());

    return (
        <Dialog open onClose={onClose} title={t(rule ? 'rule_edit' : 'rule_new')} preventExternalClose={busy} hideCloseIcon>
            <div dir={dir} ref={mark} className='zbot-dialog zbot-long zbot:grid zbot:gap-5'>
                <Field label={t('rule_name')} htmlFor={`${id}-name`}>
                    <Input id={`${id}-name`} maxLength={60} value={now.name} onChange={(e) => set({ name: e.target.value })} />
                </Field>

                <fieldset className='zbot:grid zbot:gap-3'>
                    <legend className='zbot:mb-2 zbot:text-sm zbot:font-semibold'>{t('rule_events')} <span className='zbot:font-normal zbot-quiet zbot:tabular-nums'>{t('rule_count', { count: now.events.length })}</span></legend>
                    {Object.entries(groups).map(([group, list]) => (
                        <div key={group}>
                            <label className='zbot:flex zbot:min-h-10 zbot:cursor-pointer zbot:items-center zbot:gap-3 zbot:text-sm zbot:font-medium'>
                                <Checkbox checked={list.every((one) => now.events.includes(one))} onChange={(on) => toggle(list, on)} />
                                {t(`group_${group}`)}
                            </label>
                            <div className='zbot:grid zbot:gap-x-4 zbot:ps-7 zbot:sm:grid-cols-2'>
                                {list.map((one) => (
                                    <label key={one} className='zbot:flex zbot:min-h-9 zbot:cursor-pointer zbot:items-center zbot:gap-3 zbot:text-sm'>
                                        <Checkbox checked={now.events.includes(one)} onChange={(on) => toggle([one], on)} />
                                        {choices?.names?.[one] ?? t(`evn_${one}`)}
                                    </label>
                                ))}
                            </div>
                        </div>
                    ))}
                </fieldset>

                {!server && choices && (
                    <fieldset className='zbot:grid zbot:gap-3'>
                        <legend className='zbot:mb-1 zbot:text-sm zbot:font-semibold'>{t('rule_scope')}</legend>
                        <p className='zbot:text-xs zbot-quiet'>{t('scope_about')}</p>
                        <Field label={t('scope_eggs')} htmlFor={`${id}-eggs`}>
                            <Select multiple id={`${id}-eggs`} value={now.scope.eggs.map(String)} onChange={(eggs) => set({ scope: { ...now.scope, eggs: eggs.map(Number) } })} options={choices.eggs.map((one) => ({ value: String(one.id), label: one.name, textLabel: one.name }))} placeholder={t('scope_all')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                        </Field>
                        <Field label={t('scope_nodes')} htmlFor={`${id}-nodes`}>
                            <Select multiple id={`${id}-nodes`} value={now.scope.nodes.map(String)} onChange={(nodes) => set({ scope: { ...now.scope, nodes: nodes.map(Number) } })} options={choices.nodes.map((one) => ({ value: String(one.id), label: one.name, textLabel: one.name }))} placeholder={t('scope_all')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                        </Field>
                        <Field label={t('scope_servers')} htmlFor={`${id}-servers`}>
                            <Select
                                multiple
                                id={`${id}-servers`}
                                value={now.scope.servers}
                                onSearchChange={setSearch}
                                onChange={(values) => {
                                    const servers = values.map(String);
                                    setChosen(serverList.filter((one) => servers.includes(one.id)));
                                    set({ scope: { ...now.scope, servers } });
                                }}
                                options={serverList.map((one) => ({ value: one.id, label: one.name, textLabel: one.name }))}
                                placeholder={t('scope_all')}
                                searchPlaceholder={t('search')}
                                emptyMessage={t('none_found')}
                            />
                        </Field>
                    </fieldset>
                )}

                <fieldset className='zbot:grid zbot:gap-3'>
                    <legend className='zbot:mb-2 zbot:text-sm zbot:font-semibold'>{t('rule_to')}</legend>
                    {!server && (
                        <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                            {[false, true].map((hook) => (
                                <button key={String(hook)} type='button' className='zbot-tab' aria-pressed={now.use_webhook === hook} onClick={() => set({ use_webhook: hook })}>{t(hook ? 'to_webhook' : 'to_channel')}</button>
                            ))}
                        </div>
                    )}
                    {now.use_webhook ? (
                        <Field label={t('webhook')} htmlFor={`${id}-hook`} hint={t(rule?.use_webhook ? 'webhook_kept' : 'webhook_hint')}>
                            <Input id={`${id}-hook`} dir='ltr' type='password' autoComplete='off' value={now.webhook} onChange={(e) => set({ webhook: e.target.value })} />
                        </Field>
                    ) : (
                        <Field label={t('post_channel')} htmlFor={`${id}-channel`}>
                            <Select id={`${id}-channel`} value={now.channel ?? undefined} onChange={(value) => set({ channel: String(value) })} options={channels.map((one) => ({ value: one.id, label: `#${one.name}`, textLabel: `#${one.name}` }))} placeholder={t('choose')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                        </Field>
                    )}
                    {!server && (
                        <Field label={t('rule_mention')} htmlFor={`${id}-mention`}>
                            <Select
                                id={`${id}-mention`}
                                value={now.mention || 'none'}
                                onChange={(value) => set({ mention: value === 'none' ? '' : String(value) })}
                                options={[{ value: 'none', label: t('mention_none'), textLabel: t('mention_none') }, { value: 'everyone', label: t('mention_everyone'), textLabel: t('mention_everyone') }, ...options(roles, now.mention && now.mention !== 'everyone' ? [now.mention] : [], '@')]}
                                searchPlaceholder={t('search')}
                                emptyMessage={t('none_found')}
                            />
                        </Field>
                    )}
                    <div className='zbot:grid zbot:grid-cols-2 zbot:gap-3'>
                        <Field label={`${t('quiet')}: ${t('quiet_from')}`} htmlFor={`${id}-from`}>
                            <Input id={`${id}-from`} type='time' value={now.quiet_from ?? ''} onChange={(e) => set({ quiet_from: e.target.value || null })} />
                        </Field>
                        <Field label={t('quiet_to')} htmlFor={`${id}-to`}>
                            <Input id={`${id}-to`} type='time' value={now.quiet_to ?? ''} onChange={(e) => set({ quiet_to: e.target.value || null })} />
                        </Field>
                    </div>
                    <Switch controlPosition='end' label={t('bundle')} checked={now.bundle} onChange={(bundle) => set({ bundle })} />
                    <Switch controlPosition='end' label={t('rule_on')} checked={now.enabled} onChange={(enabled) => set({ enabled })} />
                </fieldset>

                <Field label={t('rule_text')} htmlFor={`${id}-text`} hint={t('rule_text_hint')}>
                    <Input id={`${id}-text`} maxLength={500} value={now.text ?? ''} onChange={(e) => set({ text: e.target.value })} />
                </Field>

                {event && (
                    <div className='zbot:grid zbot:gap-2'>
                        <Field label={t('preview_event')} htmlFor={`${id}-sample`}>
                            <Select id={`${id}-sample`} value={event} onChange={(value) => setSample(String(value))} options={now.events.map((one) => ({ value: one, label: choices?.names?.[one] ?? t(`evn_${one}`), textLabel: choices?.names?.[one] ?? t(`evn_${one}`) }))} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                        </Field>
                        <figure className='zbot-preview' translate='no' aria-label={t('preview')}>
                            <figcaption className='zbot:text-xs zbot:font-semibold'><bdi>{preview.data?.name ?? ''}</bdi></figcaption>
                            <div dir='auto' className='zbot:whitespace-pre-wrap zbot:wrap-anywhere zbot:text-sm'><Markdown text={preview.data?.content ?? '…'} /></div>
                        </figure>
                    </div>
                )}
            </div>
            <Dialog.Footer>
                <Button isSecondary disabled={busy} onClick={onClose}>{t('cancel')}</Button>
                <Button isLoading={busy} disabled={!ready} onClick={() => void save()}>{t('save')}</Button>
            </Dialog.Footer>
        </Dialog>
    );
}
