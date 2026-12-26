import { Card, Select, Spinner } from '@pterodactyl/sdk';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { type ReactNode, useId, useState } from 'react';
import { type Access, findLinks, getAccess, type PanelRule, type Places } from './api';
import { options } from './Limits';
import { Dot, Field, Problem } from './parts';
import { useWords } from './words';

type Rules = Record<string, PanelRule>;
type No = Access['rows'][number]['no'][string];

const toneOf = (no: No) => (no === null ? 'good' : no === 'not_your_role' || no === 'only_admin' || no === 'only_team' ? 'wait' : 'none');

/** Channels down, commands across: what somebody finds, and a press on a place opens or closes it. The panel answers with what the chat itself asks. */
export default function Rights({ rules, places, onChange, children }: { rules: Rules; places: Places; onChange: (rules: Rules) => void; children: ReactNode }) {
    const { t } = useWords();
    const id = useId();
    const [roles, setRoles] = useState<string[]>([]);
    const [person, setPerson] = useState<number | null>(null);
    const [search, setSearch] = useState('');
    const people = useQuery({ queryKey: ['zbot', 'links', 'find', search], queryFn: () => findLinks(search), staleTime: 30_000, placeholderData: keepPreviousData });
    const { data, error, isFetching, refetch } = useQuery({ queryKey: ['zbot', 'access', rules, roles, person], queryFn: () => getAccess(rules, person === null ? roles : [], person), placeholderData: keepPreviousData, staleTime: 10_000 });
    const why = (no: Exclude<No, null>) => t({ off: 'why_off', not_private: 'why_private', not_here: 'why_here', not_your_role: 'why_role', only_admin: 'why_admin', only_team: 'why_team' }[no]);
    const turn = (command: string, channel: string | null) => {
        const rule = rules[command];
        if (channel === null) return onChange({ ...rules, [command]: { ...rule, private: !rule.private } });
        const closed = rule.closed.includes(channel);
        const open = !closed && (rule.channels.length === 0 || rule.channels.includes(channel));
        onChange({ ...rules, [command]: open ? { ...rule, closed: [...rule.closed, channel] } : { ...rule, closed: rule.closed.filter((one) => one !== channel), channels: rule.channels.length === 0 || rule.channels.includes(channel) ? rule.channels : [...rule.channels, channel] } });
    };
    const commands = data ? Object.keys(data.names) : [];
    const found = (data?.rows ?? []).flatMap((row) => commands.map((command) => row.no[command]));

    return (
        <Card title={t('rights_title')} className='zbot-rights'>
            <p className='zbot:mb-4 zbot:max-w-2xl zbot:text-sm zbot:text-pretty zbot-quiet'>{t('rights_about')}</p>
            <div className='zbot:mb-4 zbot:grid zbot:gap-4 zbot:md:grid-cols-2'>
                <Field label={t('rights_roles')} htmlFor={`${id}-roles`}>
                    <Select multiple id={`${id}-roles`} value={roles} onChange={(chosen) => { setRoles(chosen.map(String)); setPerson(null); }} options={options(places.roles, roles)} placeholder={t('rights_no_role')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                </Field>
                <Field label={t('rights_person')} htmlFor={`${id}-person`}>
                    <Select id={`${id}-person`} value={person === null ? '' : String(person)} onChange={(chosen) => { setPerson(chosen ? Number(chosen) : null); setRoles([]); }} onSearchChange={setSearch}
                        options={[{ value: '', label: t('rights_nobody'), textLabel: t('rights_nobody') }, ...(people.data ?? []).map((one) => ({ value: String(one.id), label: one.user ?? one.name, textLabel: one.user ?? one.name }))]} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                </Field>
            </div>
            {error ? (
                <Problem error={error} busy={isFetching} onAgain={() => void refetch()} />
            ) : !data ? (
                <Spinner centered />
            ) : (
                <div className='zbot-table' tabIndex={0} role='region' aria-label={t('rights_title')}>
                    <table>
                        <thead>
                            <tr>
                                <th scope='col'>{t('post_channel')}</th>
                                {commands.map((command) => <th key={command} scope='col'><bdi>/{data.names[command] || command}</bdi></th>)}
                            </tr>
                        </thead>
                        <tbody>
                            {data.rows.map((row) => (
                                <tr key={row.channel ?? ''}>
                                    <th scope='row'><bdi>{row.channel === null ? t('rights_private') : `#${places.channels.find((one) => one.id === row.channel)?.name ?? row.channel}`}</bdi></th>
                                    {commands.map((command) => {
                                        const no = row.no[command];
                                        const words = no === null ? t('rights_yes') : why(no);
                                        const fixed = !rules[command]?.on || (row.channel === null && command === 'help');
                                        return (
                                            <td key={command}>
                                                <button type='button' className='zbot-cell' disabled={fixed} title={words} aria-label={`/${data.names[command] || command}: ${words}`} onClick={() => turn(command, row.channel)}>
                                                    <Dot tone={toneOf(no)} />
                                                </button>
                                            </td>
                                        );
                                    })}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <ul className='zbot:my-4 zbot:flex zbot:flex-wrap zbot:gap-x-5 zbot:gap-y-1 zbot:text-xs zbot-quiet'>
                {(['good', 'wait', 'none'] as const).flatMap((tone) => [...new Set(found.filter((no) => toneOf(no) === tone))].map((no) => (
                    <li key={no ?? ''} className='zbot:flex zbot:items-center zbot:gap-2'><Dot tone={tone} />{no === null ? t('rights_yes') : why(no)}</li>
                )))}
            </ul>
            {children}
        </Card>
    );
}
