import { Alert, Button, Card, CopyOnClick, DropdownMenu, DropdownMenuItem, Select } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { Ellipsis } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';
import { check, disconnect, getPlaces, hello, isDone, register, type State } from './api';
import { Dot, Problem, Sure, useWork } from './parts';
import { PrivateBot, type Step, stepOf } from './Setup';
import { ago, useWords } from './words';

interface Props {
    state: State;
    onState: (state: State) => void;
    onStep: (step: Step) => void;
    onGone: () => void;
}

export default function Overview({ state, onState, onStep, onGone }: Props) {
    const { t, locale, dir } = useWords();
    const { busy, work } = useWork();
    const [sure, setSure] = useState(false);
    const done = isDone(state);
    // A further bot has only its own connection, and is removed on its own card.
    const first = state.which === null;
    // Asked when the page opens, so a revoked token or a Zrzur that is down shows here and not as "Connected".
    const health = useQuery({ queryKey: ['zbot', 'health'], queryFn: check, enabled: done, retry: false, staleTime: 30_000 });
    const broken = done && !!health.error;
    // The check also learns whether the bot became public meanwhile.
    useEffect(() => { if (health.data) onState(health.data); }, [health.data]);
    const places = useQuery({ queryKey: ['zbot', 'places'], queryFn: getPlaces, enabled: done, staleTime: 60_000 });
    const [channel, setChannel] = useState('');
    const heard = state.listening || Boolean(state.ping);

    return (
        <Card
            className='zbot-overview'
            title={
                <h2 role='status' className='zbot:flex zbot:items-center zbot:gap-2 zbot:font-semibold'>
                    <Dot tone={broken ? 'bad' : done && heard ? 'good' : 'wait'} />
                    {t(broken ? 'broken' : !done ? 'not_finished' : heard ? 'connected' : 'connecting')}
                </h2>
            }
            actions={
                <div className='zbot:flex zbot:items-center zbot:gap-2'>
                    {!done && <Button size='small' onClick={() => onStep(stepOf(state))}>{t('go_on')}</Button>}
                    <DropdownMenu
                        triggerClassName='zbot-more zbot:grid zbot:size-10 zbot:place-items-center zbot:rounded-md'
                        triggerContent={<><Ellipsis aria-hidden className='zbot:size-5' /><span className='zbot:sr-only'>{t('more')}</span></>}
                    >
                        <DropdownMenuItem onClick={() => onStep('bot')}><span dir={dir} className='zbot-item'>{t('new_token')}</span></DropdownMenuItem>
                        <DropdownMenuItem onClick={() => onStep('server')}><span dir={dir} className='zbot-item'>{t('new_server')}</span></DropdownMenuItem>
                        {first && <DropdownMenuItem onClick={() => onStep('secret')}><span dir={dir} className='zbot-item'>{t('new_secret')}</span></DropdownMenuItem>}
                        {first && <DropdownMenuItem onClick={() => onStep('address')}><span dir={dir} className='zbot-item'>{t('address')}</span></DropdownMenuItem>}
                        {first && <DropdownMenuItem onClick={() => setSure(true)}><span dir={dir} className='zbot-item'>{t('disconnect')}</span></DropdownMenuItem>}
                    </DropdownMenu>
                </div>
            }
        >
            <div className='zbot:grid zbot:gap-4'>
                {state.other_bot && <Alert type='danger'>{t('other_bot')}</Alert>}
                {!broken && <PrivateBot state={state} />}
                {broken && (
                    <div className='zbot:grid zbot:justify-items-start zbot:gap-3'>
                        <Problem error={health.error} busy={health.isFetching} onAgain={() => void health.refetch()} />
                        <Button size='small' onClick={() => onStep('bot')}>{t('new_token')}</Button>
                    </div>
                )}
                <dl className='zbot:grid zbot:gap-x-6 zbot:gap-y-4 zbot:sm:grid-cols-2 zbot:lg:grid-cols-4'>
                    <Fact name={t('bot')}>
                        <span className='zbot:flex zbot:items-center zbot:gap-2'>
                            {state.avatar && <img src={state.avatar} alt='' width={24} height={24} className='zbot:size-6 zbot:rounded-md zbot:object-cover' />}
                            <bdi className='zbot:min-w-0'>{state.bot?.name}</bdi>
                        </span>
                    </Fact>
                    <Fact name={t('server_id')}>{state.server?.name}</Fact>
                    <Fact name={t('contact')}>
                        <span className='zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-2'>
                            <Dot tone={broken ? 'bad' : state.listening || state.ping ? 'good' : 'wait'} />
                            {broken ? t('never') : state.listening ? t('listening') : state.ping ? (state.contact ? ago(state.contact, locale) : t('never')) : t('connecting')}
                        </span>
                    </Fact>
                    <Fact name={t('commands')}>
                        <span className='zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-2'>
                            <Dot tone={state.commands ? 'good' : 'wait'} />
                            {t(state.commands ? 'commands_fine' : 'commands_old')}
                        </span>
                    </Fact>
                </dl>
                {done && (
                    <div className='zbot-hello zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-2'>
                        <div className='zbot:w-full zbot:max-w-64'>
                            <Select value={channel} onChange={(value) => setChannel(String(value))} placeholder={t('hello_where')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} options={[{ value: '', label: t('hello_me'), textLabel: t('hello_me') }, ...(places.data?.channels ?? []).map((one) => ({ value: one.id, label: `#${one.name}`, textLabel: `#${one.name}` }))]} />
                        </div>
                        <Button size='small' isLoading={busy && !sure} onClick={() => void work(async () => onState(await hello(channel || null)), t('hello_sent'))}>{t('hello_send')}</Button>
                    </div>
                )}
                <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                    {done && <Button size='small' isSecondary isLoading={busy && !sure} onClick={() => void work(async () => onState(await check()), t('check_fine'))}>{t('check')}</Button>}
                    {!state.commands && <Button size='small' isLoading={busy} onClick={() => void work(async () => onState(await register()), t('saved'))}>{t('commands_again')}</Button>}
                    {state.invite && <CopyOnClick text={state.invite}><Button size='small' isSecondary>{t('invite_copy')}</Button></CopyOnClick>}
                </div>
            </div>
            {sure && (
                <Sure
                    title={t('disconnect_ask')}
                    text={t('disconnect_text')}
                    yes={t('disconnect')}
                    busy={busy}
                    onClose={() => setSure(false)}
                    onYes={() => void work(disconnect).then((gone) => { if (gone) { setSure(false); onGone(); } })}
                />
            )}
        </Card>
    );
}

function Fact({ name, children }: { name: string; children: ReactNode }) {
    return (
        <div className='zbot:min-w-0'>
            <dt className='zbot:text-xs zbot-quiet'>{name}</dt>
            <dd className='zbot:mt-1 zbot:text-sm zbot:wrap-anywhere'>{children}</dd>
        </div>
    );
}
