import { Alert, Button, Card, CopyOnClick, Input, LinkButton, Switch, httpErrorToHuman } from '@pterodactyl/sdk';
import { type FormEvent, type ReactNode, useEffect, useId, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { found, getPortal, isDone, saveBot, saveSecret, saveServer, type State } from './api';
import { Dot, Field, useWork } from './parts';
import { useWords } from './words';

export type Step = 'bot' | 'server' | 'secret' | 'address';

const steps: Step[] = ['bot', 'server', 'secret', 'address'];
const portal = 'https://developers.zrzur.com';

/** The first step that is not done. */
export const stepOf = (state: State): Step => (!state.bot ? 'bot' : 'server');

interface Props {
    state: State;
    step: Step;
    onState: (state: State) => void;
    onStep: (step: Step | null) => void;
    onLeave: (() => void) | undefined;
}

export default function Setup({ state, step, onState, onStep, onLeave }: Props) {
    const { t } = useWords();
    const names: Record<Step, string> = { bot: t('step_bot'), server: t('step_server'), secret: t('step_secret'), address: t('step_address') };
    const done: Record<Step, boolean> = { bot: !!state.bot, server: isDone(state), secret: state.secret, address: !!state.ping };
    const saved = (next: State) => {
        onState(next);
        onStep(isDone(next) ? null : stepOf(next));
    };

    return (
        <Card className='zbot-setup zbot-in'>
            <ol className='zbot:grid'>
                {steps.filter((one) => one === 'bot' || one === 'server' || one === step).map((one, at) => (
                    <li key={one} aria-current={one === step ? 'step' : undefined} className='zbot-step zbot:grid zbot:gap-4 zbot:border-border zbot:py-4 zbot:first:pt-0 zbot:last:pb-0 zbot:not-first:border-t'>
                        <div className='zbot:flex zbot:min-h-6 zbot:items-center zbot:gap-3'>
                            <span className={`zbot:w-4 zbot:text-sm zbot:tabular-nums ${one === step ? 'zbot:font-semibold' : 'zbot-quiet'}`}>{at + 1}</span>
                            <h2 className={`zbot:min-w-0 zbot:flex-1 zbot:text-sm ${one === step ? 'zbot:font-semibold' : 'zbot-quiet'}`}>{names[one]}</h2>
                            {done[one] && (
                                <span className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-xs zbot-quiet'>
                                    <Dot tone='good' />
                                    {t('step_done')}
                                </span>
                            )}
                            {done[one] && one !== step && <Button size='small' isSecondary aria-label={`${t('change')}: ${names[one]}`} onClick={() => onStep(one)}>{t('change')}</Button>}
                        </div>
                        {one === step && (
                            <div className='zbot-in zbot:grid zbot:max-w-2xl zbot:gap-4 zbot:sm:ps-7'>
                                {one === 'bot' && <BotStep state={state} onSaved={saved} />}
                                {one === 'server' && <ServerStep state={state} onSaved={saved} />}
                                {one === 'secret' && <SecretStep state={state} onSaved={(next) => { onState(next); onStep(null); }} />}
                                {one === 'address' && <AddressStep state={state} />}
                            </div>
                        )}
                    </li>
                ))}
            </ol>
            {onLeave && (
                <div className='zbot:mt-4 zbot:flex zbot:justify-end zbot:border-t zbot:border-border zbot:pt-4'>
                    <Button isSecondary onClick={onLeave}>{t(isDone(state) ? 'cancel' : 'later')}</Button>
                </div>
            )}
        </Card>
    );
}

const Text = ({ children }: { children: ReactNode }) => <p className='zbot:text-sm zbot:text-pretty zbot-quiet'>{children}</p>;

function PortalLink({ state }: { state: State }) {
    const { t } = useWords();
    // An own Zrzur has its portal in its own app.
    const to = !state.own ? portal : state.app ? `${state.app}/developers` : null;
    return to ? <div><LinkButton isSecondary href={to} target='_blank' rel='noreferrer'>{t('portal')}</LinkButton></div> : null;
}

// The Start link only reaches a public bot, and Zrzur makes new ones private.
export function PrivateBot({ state }: { state: State }) {
    const { t } = useWords();
    if (!state.bot || state.public) return null;
    return (
        <div className='zbot-private'>
            <Alert type='warning'>
                <div className='zbot:grid zbot:justify-items-start zbot:gap-2'>
                    {t('private_bot')}
                    {state.app && <LinkButton isSecondary href={`${state.app}/developers/${state.bot.id}`} target='_blank' rel='noreferrer'>{t('open_bot')}</LinkButton>}
                </div>
            </Alert>
        </div>
    );
}

function BotStep({ state, onSaved }: { state: State; onSaved: (state: State) => void }) {
    const { t } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [token, setToken] = useState('');
    const [own, setOwn] = useState(state.own);
    const [api, setApi] = useState(state.own ? state.api : '');
    const address = api.trim().replace(/\/+$/, '');
    const looked = useQuery({ queryKey: ['zbot', 'portal', address], queryFn: () => getPortal(address), enabled: own && /^https?:\/\/[^/]+\.?[^/]*/.test(address) && address.length > 11, retry: false, staleTime: 60_000 });
    const send = (event: FormEvent) => {
        event.preventDefault();
        void work(async () => onSaved(await saveBot(token.trim(), own ? api.trim() : null)));
    };
    return (
        <form onSubmit={send} className='zbot:grid zbot:gap-4'>
            <Text>{t('step_bot_text')}</Text>
            <PortalLink state={{ ...state, own, app: looked.data?.app ?? (address === state.api ? state.app : null) }} />
            <Field label={t('token')} htmlFor={id} hint={t('token_kept')}>
                <Input id={id} type='password' autoComplete='off' dir='ltr' value={token} onValueChange={setToken} />
            </Field>
            <Switch label={t('own')} checked={own} onChange={setOwn} />
            {own && (
                <Field label={t('api')} htmlFor={`${id}-api`}>
                    <Input id={`${id}-api`} type='url' dir='ltr' placeholder='https://api.example.com' value={api} onValueChange={setApi} />
                </Field>
            )}
            <div><Button type='submit' isLoading={busy} disabled={!token.trim() || (own && !api.trim())}>{t('check_token')}</Button></div>
        </form>
    );
}

function ServerStep({ state, onSaved }: { state: State; onSaved: (state: State) => void }) {
    const { t } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [server, setServer] = useState('');
    // Looks again on its own, so the server appears as soon as the bot was added.
    const { data, error } = useQuery({ queryKey: ['zbot', 'found'], queryFn: found, refetchInterval: 5000, gcTime: 0, retry: false });
    const choose = (which: string) => void work(async () => onSaved(await saveServer(which)));
    const one = !state.server && data?.length === 1 ? data[0].id : null;
    // One server and none chosen yet: there is nothing to ask.
    useEffect(() => {
        if (one) choose(one);
    }, [one]);
    return (
        <div className='zbot:grid zbot:gap-4'>
            <Text>{t('step_server_text')}</Text>
            <PrivateBot state={state} />
            {state.invite && (
                <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                    <LinkButton href={state.invite} target='_blank' rel='noreferrer'>{t('invite')}</LinkButton>
                    <CopyOnClick text={state.invite}><Button type='button' isSecondary>{t('invite_copy')}</Button></CopyOnClick>
                </div>
            )}
            {data && data.length > 0 ? (
                <ul className='zbot-found zbot:grid zbot:gap-2'>
                    {data.map((each) => (
                        <li key={each.id} className='zbot:flex zbot:flex-wrap zbot:items-center zbot:justify-between zbot:gap-3'>
                            <bdi className='zbot:min-w-0 zbot:text-sm zbot:font-medium zbot:wrap-anywhere'>{each.name}</bdi>
                            <Button size='small' isSecondary={each.id !== state.server?.id} isLoading={busy} onClick={() => choose(each.id)}>{t('use_server')}</Button>
                        </li>
                    ))}
                </ul>
            ) : (
                <p role='status' className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-sm zbot-quiet'>
                    <Dot tone='wait' pulse />
                    {error ? httpErrorToHuman(error) : t('found_waiting')}
                </p>
            )}
            <details>
                <summary className='zbot:cursor-pointer zbot:py-2 zbot:text-sm zbot-quiet'>{t('by_hand')}</summary>
                <form onSubmit={(event) => { event.preventDefault(); choose(server.trim()); }} className='zbot:grid zbot:gap-3 zbot:pt-2'>
                    <Field label={t('server_id')} htmlFor={id} hint={t('server_hint')}>
                        <Input id={id} dir='ltr' autoComplete='off' value={server} onValueChange={setServer} />
                    </Field>
                    <div><Button type='submit' isLoading={busy} disabled={!server.trim()}>{t('check_token')}</Button></div>
                </form>
            </details>
        </div>
    );
}

function SecretStep({ state, onSaved }: { state: State; onSaved: (state: State) => void }) {
    const { t } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [secret, setSecret] = useState('');
    const send = (event: FormEvent) => {
        event.preventDefault();
        void work(async () => onSaved(await saveSecret(secret.trim())));
    };
    return (
        <form onSubmit={send} className='zbot:grid zbot:gap-4'>
            <Text>{t('step_secret_text')}</Text>
            <Alert type='info'>{t('yours')}</Alert>
            <PortalLink state={state} />
            <Field label={t('secret')} htmlFor={id} hint={t('token_kept')}>
                <Input id={id} type='password' autoComplete='off' dir='ltr' value={secret} onValueChange={setSecret} />
            </Field>
            <div><Button type='submit' isLoading={busy} disabled={!secret.trim()}>{t('save')}</Button></div>
        </form>
    );
}

function AddressStep({ state }: { state: State }) {
    const { t } = useWords();
    const id = useId();
    const [slow, setSlow] = useState(false);
    useEffect(() => {
        const timer = setTimeout(() => setSlow(true), 1000);
        return () => clearTimeout(timer);
    }, []);
    return (
        <>
            <Text>{t('step_address_text')}</Text>
            <Alert type='info'>{t('yours')}</Alert>
            {!state.reachable && <Alert type='warning'>{t('no_https')}</Alert>}
            {state.other_bot && <Alert type='danger'>{t('other_bot')}</Alert>}
            <Field label={t('address')} htmlFor={id}>
                <div className='zbot:flex zbot:gap-2'>
                    <div className='zbot:min-w-0 zbot:flex-1'><Input id={id} readOnly dir='ltr' value={state.address} onFocus={(event) => event.currentTarget.select()} /></div>
                    <CopyOnClick text={state.address}><Button type='button' className='zbot:shrink-0'>{t('copy')}</Button></CopyOnClick>
                </div>
            </Field>
            <PortalLink state={state} />
            {!isDone(state) && (
                <p role='status' className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-sm zbot-quiet'>
                    <Dot tone='wait' pulse />
                    {slow ? t('waiting') : ''}
                </p>
            )}
        </>
    );
}
