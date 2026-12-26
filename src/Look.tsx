import { Button, Card, Input, Select, Spinner, Switch } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useId, useState } from 'react';
import { getPlaces, type LookData, saveBuyers, saveLook, saveOwnBots, type State } from './api';
import { languages, options, same } from './Limits';
import { Dot, Field, useWork } from './parts';
import { useWords } from './words';

export const lookOf = (state: State): LookData => ({ name: state.look.name, colour: state.look.colour, foot: state.look.foot, language: state.language, fixed: state.fixed, owners: state.owners.on, channels: state.owners.channels });

/** Ready ones that can be told apart on dark and on light. */
const colours = ['#7c6cf0', '#3f8fe0', '#1fa3a3', '#3fb27f', '#d99a2b', '#e0683c', '#d9568c', '#8a8fa3'];

export default function Look({ state, onState }: { state: State; onState: (state: State) => void }) {
    const { t } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [now, setNow] = useState(() => lookOf(state));
    const colour = now.colour || '#3fb27f';

    return (
        <Card title={t('look_title')} className='zbot-look'>
            <div className='zbot-beside'>
            <form
                className='zbot:grid zbot:max-w-xl zbot:gap-5'
                onSubmit={(event) => {
                    event.preventDefault();
                    void work(async () => { const next = await saveLook(now); onState(next); setNow(lookOf(next)); }, t('saved'));
                }}
            >
                <Field label={t('look_name')} htmlFor={`${id}-name`} hint={t('look_name_hint')}>
                    <Input id={`${id}-name`} maxLength={32} value={now.name} placeholder={state.bot?.name} onChange={(event) => setNow({ ...now, name: event.target.value })} />
                </Field>
                <Field label={t('language')} htmlFor={`${id}-language`}>
                    <Select id={`${id}-language`} value={now.language} onChange={(language) => setNow({ ...now, language: String(language) })} options={Object.entries(languages).map(([value, label]) => ({ value, label, textLabel: label }))} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                </Field>
                <Switch controlPosition='end' label={t('fixed')} description={t('fixed_about')} checked={now.fixed} onChange={(fixed) => setNow({ ...now, fixed })} />
                <fieldset className='zbot:grid zbot:gap-2'>
                    <legend className='zbot:mb-2 zbot:text-sm zbot:font-medium'>{t('look_colour')}</legend>
                    <Switch controlPosition='end' label={t('look_colour_state')} checked={!now.colour} onChange={(byState) => setNow({ ...now, colour: byState ? '' : colour })} />
                    {now.colour && (
                        <div className='zbot-in zbot:flex zbot:flex-wrap zbot:gap-2'>
                            {colours.map((one) => <button key={one} type='button' className='zbot-paintpot' style={{ background: one }} aria-pressed={now.colour.toLowerCase() === one} aria-label={one} onClick={() => setNow({ ...now, colour: one })} />)}
                        </div>
                    )}
                    {now.colour && (
                        <label className='zbot-in zbot:flex zbot:min-h-10 zbot:items-center zbot:gap-3 zbot:text-sm'>
                            <input type='color' className='zbot-colour' value={colour} onChange={(event) => setNow({ ...now, colour: event.target.value })} />
                            {t('look_colour_own')}
                        </label>
                    )}
                </fieldset>
                <Field label={t('look_foot')} htmlFor={`${id}-foot`} hint={t('look_foot_hint')}>
                    <Input id={`${id}-foot`} maxLength={100} value={now.foot} onChange={(event) => setNow({ ...now, foot: event.target.value })} />
                </Field>
                <div><Button type='submit' isLoading={busy} disabled={same(now, lookOf(state))}>{t('save')}</Button></div>
            </form>
            <Sample state={state} now={now} />
            </div>
        </Card>
    );
}

/** A card of a server as it will look, drawn from what is chosen. */
function Sample({ state, now }: { state: State; now: LookData }) {
    const { t } = useWords();
    return (
        <figure className='zbot-preview zbot:self-start' translate='no' aria-label={t('preview')}>
            <figcaption className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-sm zbot:font-semibold'>
                {state.avatar && <img src={state.avatar} alt='' width={24} height={24} className='zbot:size-6 zbot:rounded-md zbot:object-cover' />}
                <bdi>{now.name.trim() || state.bot?.name}</bdi>
            </figcaption>
            <div className='zbot-embed' style={{ borderInlineStartColor: now.colour || '#3fb27f' }}>
                <p className='zbot:text-sm zbot:font-semibold'>Survival</p>
                <dl className='zbot:flex zbot:flex-wrap zbot:gap-x-6 zbot:gap-y-1 zbot:text-sm'>
                    <div><dt className='zbot:font-medium'>{t('sample_state')}</dt><dd>{t('sample_online')}</dd></div>
                    <div><dt className='zbot:font-medium'>{t('sample_players')}</dt><dd>12 / 20</dd></div>
                </dl>
                {now.foot.trim() && <p className='zbot:mt-1 zbot:text-xs zbot:wrap-anywhere zbot-quiet'><bdi>{now.foot}</bdi></p>}
            </div>
        </figure>
    );
}

export function Owners({ state, onState }: { state: State; onState: (state: State) => void }) {
    const { t } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [now, setNow] = useState(() => lookOf(state));
    const { data } = useQuery({ queryKey: ['zbot', 'places'], queryFn: getPlaces, staleTime: 30_000 });

    return (
        <Card title={t('owners_title')} className='zbot-owners'>
            <form
                className='zbot:grid zbot:max-w-xl zbot:gap-4'
                onSubmit={(event) => {
                    event.preventDefault();
                    void work(async () => { const next = await saveLook(now); onState(next); setNow(lookOf(next)); }, t('saved'));
                }}
            >
                <Switch controlPosition='end' label={t('owners_on')} description={t('owners_about')} checked={now.owners} onChange={(owners) => setNow({ ...now, owners })} />
                {now.owners && (!data ? <Spinner centered /> : (
                    <Field label={t('owners_channels')} htmlFor={`${id}-channels`}>
                        <Select multiple id={`${id}-channels`} value={now.channels} onChange={(channels) => setNow({ ...now, channels: channels.map(String) })} options={options(data.channels, now.channels, '#')} placeholder={t('choose')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                    </Field>
                ))}
                <div><Button type='submit' isLoading={busy} disabled={same(now, lookOf(state))}>{t('save')}</Button></div>
            </form>
        </Card>
    );
}

/** A role in the chat for everybody whose server from the shop is running. */
export function Buyers({ state, onState }: { state: State; onState: (state: State) => void }) {
    const { t } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const now = state.buyers?.role ?? '';
    const problem = state.buyers?.problem ?? '';
    const [role, setRole] = useState(now);
    const { data } = useQuery({ queryKey: ['zbot', 'places'], queryFn: getPlaces, staleTime: 30_000 });

    return (
        <Card title={t('buyers_title')} className='zbot-buyers'>
            <form
                className='zbot:grid zbot:max-w-xl zbot:gap-4'
                onSubmit={(event) => {
                    event.preventDefault();
                    void work(async () => onState(await saveBuyers(role)), t('saved'));
                }}
            >
                <p className='zbot:text-sm zbot-quiet'>{t('buyers_about')}</p>
                {problem !== '' && now !== '' && <p role='alert' className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-sm'><Dot tone='bad' />{t(problem === 'role_may_not' ? 'buyers_may_not' : 'buyers_gone')}</p>}
                {!data ? <Spinner centered /> : (
                    <Field label={t('buyers_role')} htmlFor={id}>
                        <Select id={id} value={role || 'none'} onChange={(value) => setRole(value === 'none' ? '' : String(value))} options={[{ value: 'none', label: t('buyers_none') }, ...options(data.roles.filter((one) => one.givable), role ? [role] : [])]} searchPlaceholder={t('search')} />
                    </Field>
                )}
                <div><Button type='submit' isLoading={busy} disabled={role === now}>{t('save')}</Button></div>
            </form>
        </Card>
    );
}

/** Whether servers may have a bot of their own, and how many of them the panel carries. */
export function OwnBots({ state, onState }: { state: State; onState: (state: State) => void }) {
    const { t } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [on, setOn] = useState(state.own_bots.on);
    const [most, setMost] = useState(String(state.own_bots.most));
    const number = Number(most);
    const fine = Number.isInteger(number) && number >= 1 && number <= state.own_bots.limit;

    return (
        <Card title={t('own_bots_title')} className='zbot-ownbots'>
            <form
                className='zbot:grid zbot:max-w-xl zbot:gap-4'
                onSubmit={(event) => {
                    event.preventDefault();
                    void work(async () => onState(await saveOwnBots(on, number)), t('saved'));
                }}
            >
                <Switch controlPosition='end' label={t('own_bots_on')} description={t('own_bots_about')} checked={on} onChange={setOn} />
                {on && (
                    <Field label={t('own_bots_most')} htmlFor={id} hint={t('own_bots_count', { count: state.own_bots.count, limit: state.own_bots.limit })}>
                        <Input id={id} type='number' min={1} max={state.own_bots.limit} value={most} onChange={(event) => setMost(event.target.value)} />
                    </Field>
                )}
                <div><Button type='submit' isLoading={busy} disabled={!fine || (on === state.own_bots.on && number === state.own_bots.most)}>{t('save')}</Button></div>
            </form>
        </Card>
    );
}
