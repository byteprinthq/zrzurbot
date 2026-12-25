import { Button, Card, Select, Spinner, Switch } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useId, useState } from 'react';
import { type CommandRule, getPlaces, type Places, saveCommands, type State } from './api';
import { options, same } from './Limits';
import { Field, Problem, useWork } from './parts';
import { useWords } from './words';

export default function Commands({ rules, onState }: { rules: Record<string, CommandRule>; onState: (state: State) => void }) {
    const { t } = useWords();
    const { busy, work } = useWork();
    const [now, setNow] = useState(rules);
    const { data, error, isFetching, refetch } = useQuery({ queryKey: ['zbot', 'places'], queryFn: getPlaces, staleTime: 30_000 });

    return (
        <Card title={t('commands_title')} className='zbot-commands'>
            <p className='zbot:mb-4 zbot:max-w-2xl zbot:text-sm zbot:text-pretty zbot-quiet'>{t('commands_about')}</p>
            {error && !data ? (
                <Problem error={error} busy={isFetching} onAgain={() => void refetch()} />
            ) : !data ? (
                <Spinner centered />
            ) : (
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        void work(async () => { const next = await saveCommands(now); onState(next); setNow(next.command_rules); }, t('saved'));
                    }}
                >
                    <CommandList rules={now} places={data} onChange={setNow} />
                    <Button type='submit' isLoading={busy} disabled={same(now, rules)}>{t('save')}</Button>
                </form>
            )}
        </Card>
    );
}

/** Each command with its switch, and who may use it where. */
export function CommandList({ rules, places, onChange }: { rules: Record<string, CommandRule>; places: Places; onChange: (rules: Record<string, CommandRule>) => void }) {
    const { t } = useWords();
    const id = useId();
    const names: Record<string, string> = {
        help: t('cmd_help'), link: t('cmd_link'), servers: t('cmd_servers'), server: t('cmd_server'), console: t('cmd_console'), players: t('cmd_players'), backup: t('cmd_backup'), schedule: t('cmd_schedule'),
        status: t('cmd_status'), tickets: t('cmd_tickets'),
    };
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
