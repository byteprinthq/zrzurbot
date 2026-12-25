import { Button, Card, Checkbox, Select, Spinner, Switch } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useId, useState } from 'react';
import { getPlaces, type Limits as Given, type Named, saveLimits, type State } from './api';
import { Field, Problem, useWork } from './parts';
import { useWords } from './words';

const actions = ['start', 'stop', 'restart', 'kill', 'console', 'command', 'players', 'moderate', 'backup', 'restore', 'schedule', 'alerts'] as const;
export const languages = { en: 'English', ar: 'العربية', de: 'Deutsch', fr: 'Français', es: 'Español', ru: 'Русский', 'zh-Hans': '简体中文' };

/** What was chosen stays in the list, even when the channel or role is gone by now. */
export const options = (all: Named[], chosen: string[], mark = '') => [
    ...all.map(({ id, name }) => ({ value: id, label: mark + name, textLabel: mark + name })),
    ...chosen.filter((id) => !all.some((one) => one.id === id)).map((id) => ({ value: id, label: id, textLabel: id })),
];

export const same = (one: unknown, other: unknown) => JSON.stringify(one) === JSON.stringify(other);

export default function Limits({ limits, onState }: { limits: Given; onState: (state: State) => void }) {
    const { t } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [now, setNow] = useState(limits);
    const { data, error, isFetching, refetch } = useQuery({ queryKey: ['zbot', 'places'], queryFn: getPlaces, staleTime: 30_000 });
    const names: Record<(typeof actions)[number], string> = {
        start: t('action_start'), stop: t('action_stop'), restart: t('action_restart'), kill: t('action_kill'), console: t('action_console'),
        command: t('action_command'), players: t('action_players'), backup: t('action_backup'), schedule: t('action_schedule'),
        moderate: t('action_moderate'), restore: t('action_restore'), alerts: t('action_alerts'),
    };
    const toggle = (action: string) => (on: boolean) => setNow({ ...now, actions: actions.filter((one) => (one === action ? on : now.actions.includes(one))) });

    return (
        <Card title={t('limits')} className='zbot-limits'>
            <p className='zbot:mb-5 zbot:max-w-2xl zbot:text-sm zbot:text-pretty zbot-quiet'>{t('limits_about')}</p>
            {error ? (
                <Problem error={error} busy={isFetching} onAgain={() => void refetch()} />
            ) : !data ? (
                <Spinner centered />
            ) : (
                <form
                    className='zbot:grid zbot:gap-5'
                    onSubmit={(event) => {
                        event.preventDefault();
                        void work(async () => { const next = await saveLimits(now); onState(next); setNow(next.limits); }, t('saved'));
                    }}
                >
                    <fieldset>
                        <legend className='zbot:mb-2 zbot:text-sm zbot:font-medium'>{t('actions')}</legend>
                        <div className='zbot:grid zbot:gap-x-4 zbot:sm:grid-cols-2 zbot:lg:grid-cols-3'>
                            {actions.map((action) => (
                                <label key={action} htmlFor={`${id}-${action}`} className='zbot:flex zbot:min-h-10 zbot:cursor-pointer zbot:items-center zbot:gap-3 zbot:text-sm'>
                                    <Checkbox id={`${id}-${action}`} checked={now.actions.includes(action)} onChange={toggle(action)} />
                                    {names[action]}
                                </label>
                            ))}
                        </div>
                    </fieldset>
                    <div className='zbot:grid zbot:gap-5 zbot:md:grid-cols-2'>
                        <Field label={t('channels')} htmlFor={`${id}-channels`}>
                            <Select multiple id={`${id}-channels`} value={now.channels} onChange={(channels) => setNow({ ...now, channels: channels.map(String) })} options={options(data.channels, now.channels, '#')} placeholder={t('channels_all')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                        </Field>
                        <Field label={t('roles')} htmlFor={`${id}-roles`}>
                            <Select multiple id={`${id}-roles`} value={now.roles} onChange={(roles) => setNow({ ...now, roles: roles.map(String) })} options={options(data.roles, now.roles)} placeholder={t('roles_all')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                        </Field>
                    </div>
                    <Switch controlPosition='end' label={t('show_address')} description={t('show_address_text')} checked={now.address} onChange={(address) => setNow({ ...now, address })} />
                    <div><Button type='submit' isLoading={busy} disabled={same(now, limits)}>{t('save')}</Button></div>
                </form>
            )}
        </Card>
    );
}
