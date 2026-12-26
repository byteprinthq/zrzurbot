import { Button, Card, Input, Select, Spinner, Switch } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useId, useState } from 'react';
import { type CommandRule, findLinks, getPlaces, type PanelRule, type Places, saveCommands, type State } from './api';
import { options, same } from './Limits';
import { Field, Problem, useWork } from './parts';
import Rights from './Rights';
import { span, useWords } from './words';

type Rules = Record<string, PanelRule>;

const waits = [0, 5, 15, 30, 60, 300, 900, 3600];

export default function Commands({ rules, people, onState }: { rules: Rules; people: Record<string, string>; onState: (state: State) => void }) {
    const { t } = useWords();
    const { busy, work } = useWork();
    const [now, setNow] = useState(rules);
    const [open, setOpen] = useState<string | null>(null);
    const { data, error, isFetching, refetch } = useQuery({ queryKey: ['zbot', 'places'], queryFn: getPlaces, staleTime: 30_000 });
    const save = () => void work(async () => { const next = await saveCommands(now); onState(next); setNow(next.command_rules); }, t('saved'));
    const button = <Button type='button' isLoading={busy} disabled={same(now, rules)} onClick={save}>{t('save')}</Button>;

    return (
        <>
            <Card title={t('commands_title')} className='zbot-commands'>
                <p className='zbot:mb-4 zbot:max-w-2xl zbot:text-sm zbot:text-pretty zbot-quiet'>{t('commands_about_more')}</p>
                {error && !data ? (
                    <Problem error={error} busy={isFetching} onAgain={() => void refetch()} />
                ) : !data ? (
                    <Spinner centered />
                ) : (
                    <>
                        <ul className='zbot:mb-4 zbot:grid'>
                            {Object.entries(now).map(([command, rule]) => (
                                <One key={command} command={command} rule={rule} places={data} people={people} open={open === command} onOpen={() => setOpen(open === command ? null : command)} onChange={(part) => setNow({ ...now, [command]: { ...rule, ...part } })} />
                            ))}
                        </ul>
                        {button}
                    </>
                )}
            </Card>
            {data && <Rights rules={now} places={data} onChange={setNow}>{button}</Rights>}
        </>
    );
}

function useNames(): Record<string, string> {
    const { t } = useWords();
    return {
        help: t('cmd_help'), link: t('cmd_link'), servers: t('cmd_servers'), server: t('cmd_server'), console: t('cmd_console'), players: t('cmd_players'), backup: t('cmd_backup'), schedule: t('cmd_schedule'),
        status: t('cmd_status'), tickets: t('cmd_tickets'), shop: t('cmd_shop'), wallet: t('cmd_wallet'), orders: t('cmd_orders'), customer: t('cmd_customer'), sales: t('cmd_sales'),
    };
}

/** One command: its switch, what holds for it in a line, and everything about it behind "Change". */
function One({ command, rule, places, people, open, onOpen, onChange }: { command: string; rule: PanelRule; places: Places; people: Record<string, string>; open: boolean; onOpen: () => void; onChange: (part: Partial<PanelRule>) => void }) {
    const { t, locale } = useWords();
    const id = useId();
    const names = useNames();
    const [search, setSearch] = useState('');
    const found = useQuery({ queryKey: ['zbot', 'links', 'find', search], queryFn: () => findLinks(search), enabled: open, staleTime: 30_000 });
    const known = { ...people, ...Object.fromEntries((found.data ?? []).map((person) => [person.zrzur, person.user ?? person.name])) };
    const some = [...new Set([...rule.people, ...(found.data ?? []).map((person) => person.zrzur)])];
    const line = [
        rule.roles.length + rule.people.length > 0 ? t('who_some') : command === 'status' ? t('why_admin') : command === 'customer' || command === 'sales' ? t('why_team') : t('who_all'),
        rule.channels.length + rule.closed.length === 0 ? t('where_all') : t('where_some'),
        ...(rule.wait ? [t('wait_line', { time: span(rule.wait, locale) })] : []),
    ];

    return (
        <li className='zbot-command zbot:border-t zbot:border-border zbot:py-3'>
            <div className='zbot:flex zbot:flex-wrap zbot:items-center zbot:justify-between zbot:gap-x-4 zbot:gap-y-2'>
                <div className='zbot:min-w-0 zbot:flex-[1_1_16rem]'>
                    <Switch label={`\u2068/${rule.name || command}\u2069`} description={names[command]} checked={rule.on} onChange={(on) => onChange({ on })} />
                </div>
                {rule.on && <span className='zbot:flex zbot:max-w-[calc(100%-7rem)] zbot:flex-wrap zbot:gap-x-4 zbot:text-xs zbot-quiet'>{line.map((part) => <span key={part}>{part}</span>)}</span>}
                <Button size='small' isSecondary className='zbot:ms-auto' aria-expanded={open} disabled={!rule.on} onClick={onOpen}>{t(open ? 'fold' : 'change')}</Button>
            </div>
            {rule.on && open && (
                <div className='zbot-in zbot:mt-4 zbot:grid zbot:gap-4 zbot:pb-2 zbot:md:grid-cols-2'>
                    <Field label={t('cmd_name')} htmlFor={`${id}-name`} hint={t('cmd_name_hint')}>
                        <Input id={`${id}-name`} maxLength={32} value={rule.name} placeholder={command} onChange={(event) => onChange({ name: event.target.value.toLowerCase().replace(/\s+/g, '-') })} />
                    </Field>
                    <Field label={t('cmd_words')} htmlFor={`${id}-about`} hint={t('cmd_words_hint')}>
                        <Input id={`${id}-about`} maxLength={100} value={rule.about} onChange={(event) => onChange({ about: event.target.value })} />
                    </Field>
                    <Field label={t('cmd_roles')} htmlFor={`${id}-roles`}>
                        <Select multiple id={`${id}-roles`} value={rule.roles} onChange={(roles) => onChange({ roles: roles.map(String) })} options={options(places.roles, rule.roles)} placeholder={t('cmd_any')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                    </Field>
                    <Field label={t('cmd_people')} htmlFor={`${id}-people`}>
                        <Select multiple id={`${id}-people`} value={rule.people} onChange={(chosen) => onChange({ people: chosen.map(String) })} onSearchChange={setSearch} options={some.map((one) => ({ value: one, label: known[one] ?? one, textLabel: known[one] ?? one }))} placeholder={t('cmd_any')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                    </Field>
                    <Field label={t('cmd_channels')} htmlFor={`${id}-channels`}>
                        <Select multiple id={`${id}-channels`} value={rule.channels} onChange={(channels) => onChange({ channels: channels.map(String) })} options={options(places.channels, rule.channels, '#')} placeholder={t('cmd_any')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                    </Field>
                    <Field label={t('cmd_closed')} htmlFor={`${id}-closed`}>
                        <Select multiple id={`${id}-closed`} value={rule.closed} onChange={(closed) => onChange({ closed: closed.map(String) })} options={options(places.channels, rule.closed, '#')} placeholder={t('cmd_none')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                    </Field>
                    <Field label={t('cmd_wait')} htmlFor={`${id}-wait`}>
                        <Select id={`${id}-wait`} value={String(rule.wait)} onChange={(wait) => onChange({ wait: Number(wait) })} options={[...new Set([...waits, rule.wait])].sort((a, b) => a - b).map((wait) => ({ value: String(wait), label: wait ? span(wait, locale) : t('cmd_no_wait'), textLabel: wait ? span(wait, locale) : t('cmd_no_wait') }))} />
                    </Field>
                    <div className='zbot:grid zbot:content-start zbot:gap-4'>
                        {command !== 'help' && <Switch controlPosition='end' label={t('cmd_private')} checked={rule.private} onChange={(on) => onChange({ private: on })} />}
                        {(command === 'servers' || command === 'server') && <Switch controlPosition='end' label={t('cmd_share')} checked={rule.share} onChange={(share) => onChange({ share })} />}
                    </div>
                </div>
            )}
        </li>
    );
}

/** The commands of a server's own bot: each with its switch, and who may use it where. */
export function CommandList({ rules, places, onChange }: { rules: Record<string, CommandRule>; places: Places; onChange: (rules: Record<string, CommandRule>) => void }) {
    const { t } = useWords();
    const id = useId();
    const names = useNames();
    const set = (command: string, part: Partial<CommandRule>) => onChange({ ...rules, [command]: { ...rules[command], ...part } });

    return (
        <ul className='zbot:grid'>
            {Object.entries(rules).map(([command, rule]) => (
                <li key={command} className='zbot-command zbot:grid zbot:gap-3 zbot:border-t zbot:border-border zbot:py-4 zbot:lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)] zbot:lg:items-end'>
                    <Switch controlPosition='end' label={`\u2066/${command}\u2069`} description={names[command]} checked={rule.on} onChange={(on) => set(command, { on })} />
                    {rule.on && (
                        <>
                            <Field label={t('cmd_roles')} htmlFor={`${id}-r-${command}`}>
                                <Select multiple id={`${id}-r-${command}`} value={rule.roles} onChange={(roles) => set(command, { roles: roles.map(String) })} options={options(places.roles, rule.roles)} placeholder={t('cmd_any')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                            </Field>
                            <Field label={t('cmd_channels')} htmlFor={`${id}-c-${command}`}>
                                <Select multiple id={`${id}-c-${command}`} value={rule.channels} onChange={(channels) => set(command, { channels: channels.map(String) })} options={options(places.channels, rule.channels, '#')} placeholder={t('cmd_any')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                            </Field>
                        </>
                    )}
                </li>
            ))}
        </ul>
    );
}
