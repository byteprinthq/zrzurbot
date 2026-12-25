import { Alert, Button, Card, CopyOnClick, Input, LinkButton, Select, Spinner, httpErrorToHuman } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { type FormEvent, type ReactNode, useEffect, useId, useState } from 'react';
import { checkOwn, getOwn, type OwnBot as Data, ownFound, postsApi, removeOwn, saveOwnChat, saveOwnLimits, saveOwnToken } from './api';
import { CommandList } from './Commands';
import { languages, options, same } from './Limits';
import { Dot, Field, Problem, Sure, type Tone, useWork } from './parts';
import Posts from './Posts';
import { useWords } from './words';

/** A bot that knows only this one server: token, chat server, who may use it, and its cards. */
export default function OwnBot({ server, onChanged }: { server: string; onChanged: () => void }) {
    const { t } = useWords();
    const client = useQueryClient();
    const key = ['zbot', 'own', server];
    const { data, error, isFetching, refetch } = useQuery({
        queryKey: key,
        queryFn: () => getOwn(server),
        // Right after the setup its connection opens within seconds.
        refetchInterval: ({ state }) => (state.data?.chat && !state.data.listening && state.data.state === 'fine' ? 5000 : 60_000),
    });
    const set = (next: Data) => {
        client.setQueryData(key, next);
        onChanged();
    };
    const gone = () => {
        void client.resetQueries({ queryKey: key });
        onChanged();
    };

    if (!data) return <Card title={t('own_title')}>{error ? <Problem error={error} busy={isFetching} onAgain={() => void refetch()} /> : <Spinner centered />}</Card>;
    if (!data.open && !data.bot) return null;
    return data.bot && data.chat ? <Running server={server} data={data} onData={set} onGone={gone} /> : <Start server={server} data={data} onData={set} onGone={gone} />;
}

interface Part {
    server: string;
    data: Data;
    onData: (data: Data) => void;
}

function Step({ number, title, done, now, children }: { number: number; title: string; done: boolean; now: boolean; children: ReactNode }) {
    const { t } = useWords();
    return (
        <li aria-current={now ? 'step' : undefined} className='zbot-step zbot:grid zbot:gap-4 zbot:border-border zbot:py-4 zbot:last:pb-0 zbot:border-t'>
            <div className='zbot:flex zbot:min-h-6 zbot:items-center zbot:gap-3'>
                <span className={`zbot:w-4 zbot:text-sm zbot:tabular-nums ${now ? 'zbot:font-semibold' : 'zbot-quiet'}`}>{number}</span>
                <h3 className={`zbot:min-w-0 zbot:flex-1 zbot:text-sm ${now ? 'zbot:font-semibold' : 'zbot-quiet'}`}>{title}</h3>
                {done && <span className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-xs zbot-quiet'><Dot tone='good' />{t('step_done')}</span>}
            </div>
            {now && <div className='zbot-in zbot:grid zbot:max-w-2xl zbot:gap-4 zbot:sm:ps-7'>{children}</div>}
        </li>
    );
}

function Start({ server, data, onData, onGone }: Part & { onGone: () => void }) {
    const { t } = useWords();
    const [away, setAway] = useState(false);
    return (
        <Card title={t('own_title')} className='zbot-own'>
            <p className='zbot:mb-4 zbot:max-w-2xl zbot:text-sm zbot:text-pretty zbot-quiet'>{t('own_about')}</p>
            {data.full ? (
                <Alert type='info'>{t('own_is_full')}</Alert>
            ) : (
                <ol className='zbot:grid'>
                    <Step number={1} title={t('step_bot')} done={!!data.bot} now={!data.bot}><Token server={server} data={data} onData={onData} /></Step>
                    <Step number={2} title={t('step_server')} done={false} now={!!data.bot}><Chat server={server} data={data} onData={onData} /></Step>
                </ol>
            )}
            {data.bot && (
                <div className='zbot:mt-4 zbot:flex zbot:justify-end zbot:border-t zbot:border-border zbot:pt-4'>
                    <Button isSecondary onClick={() => setAway(true)}>{t('own_remove')}</Button>
                </div>
            )}
            {away && <Away server={server} onGone={onGone} onClose={() => setAway(false)} />}
        </Card>
    );
}

function Token({ server, data, onData, onCancel }: Part & { onCancel?: () => void }) {
    const { t } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [token, setToken] = useState('');
    const send = (event: FormEvent) => {
        event.preventDefault();
        void work(async () => onData(await saveOwnToken(server, token.trim())), t('saved')).then((good) => good && onCancel?.());
    };
    return (
        <form onSubmit={send} className='zbot:grid zbot:gap-4'>
            <p className='zbot:text-sm zbot:text-pretty zbot-quiet'>{t(onCancel ? 'own_token_new' : 'step_bot_text')}</p>
            {data.portal && <div><LinkButton isSecondary href={data.portal} target='_blank' rel='noreferrer'>{t('portal')}</LinkButton></div>}
            <Field label={t('token')} htmlFor={id} hint={t('token_kept')}>
                <Input id={id} type='password' autoComplete='off' dir='ltr' value={token} onValueChange={setToken} />
            </Field>
            <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                <Button type='submit' isLoading={busy} disabled={!token.trim()}>{t('check_token')}</Button>
                {onCancel && <Button type='button' isSecondary disabled={busy} onClick={onCancel}>{t('cancel')}</Button>}
            </div>
        </form>
    );
}

function Chat({ server, data, onData, onCancel }: Part & { onCancel?: () => void }) {
    const { t } = useWords();
    const { busy, work } = useWork();
    // Looks again on its own, so the server appears as soon as the bot was added.
    const found = useQuery({ queryKey: ['zbot', 'own', server, 'found'], queryFn: () => ownFound(server), refetchInterval: 5000, gcTime: 0, retry: false });
    const choose = (which: string) => void work(async () => onData(await saveOwnChat(server, which)), t('saved')).then((good) => good && onCancel?.());
    const one = !data.chat && found.data?.length === 1 ? found.data[0].id : null;
    // One server and none chosen yet: there is nothing to ask.
    useEffect(() => {
        if (one) choose(one);
    }, [one]);
    return (
        <div className='zbot:grid zbot:gap-4'>
            <p className='zbot:text-sm zbot:text-pretty zbot-quiet'>{t('step_server_text')}</p>
            <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                <LinkButton href={data.invite} target='_blank' rel='noreferrer'>{t('invite')}</LinkButton>
                <CopyOnClick text={data.invite}><Button type='button' isSecondary>{t('invite_copy')}</Button></CopyOnClick>
                {onCancel && <Button type='button' isSecondary disabled={busy} onClick={onCancel}>{t('cancel')}</Button>}
            </div>
            {found.data && found.data.length > 0 ? (
                <ul className='zbot-found zbot:grid zbot:gap-2'>
                    {found.data.map((each) => (
                        <li key={each.id} className='zbot:flex zbot:flex-wrap zbot:items-center zbot:justify-between zbot:gap-3'>
                            <bdi className='zbot:min-w-0 zbot:text-sm zbot:font-medium zbot:wrap-anywhere'>{each.name}</bdi>
                            <Button size='small' isSecondary={each.id !== data.chat?.id} isLoading={busy} onClick={() => choose(each.id)}>{t('use_server')}</Button>
                        </li>
                    ))}
                </ul>
            ) : (
                <p role='status' className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-sm zbot-quiet'>
                    <Dot tone='wait' pulse />
                    {found.error ? httpErrorToHuman(found.error) : t('found_waiting')}
                </p>
            )}
        </div>
    );
}

function Away({ server, onGone, onClose }: { server: string; onGone: () => void; onClose: () => void }) {
    const { t } = useWords();
    const { busy, work } = useWork();
    return <Sure title={t('own_remove_ask')} text={t('own_remove_text')} yes={t('own_remove')} busy={busy} onClose={onClose} onYes={() => void work(async () => { await removeOwn(server); onGone(); }).then((good) => good && onClose())} />;
}

const told = (data: Data) => ({ language: data.language, channels: data.channels, roles: data.roles, rules: data.rules });

function Running({ server, data, onData, onGone }: Part & { onGone: () => void }) {
    const { t } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [show, setShow] = useState<'token' | 'chat' | null>(null);
    const [away, setAway] = useState(false);
    const [now, setNow] = useState(() => told(data));
    const places = useQuery({ queryKey: ['zbot', 'own', server, 'places'], queryFn: postsApi(server).places, staleTime: 30_000, enabled: data.state === 'fine' || data.state === 'silent' || data.state === 'suspended' });
    const tone: Tone = data.state === 'fine' ? (data.listening ? 'good' : 'wait') : data.state === 'suspended' || data.state === 'closed' ? 'none' : 'bad';
    const take = (next: Data) => {
        onData(next);
        setNow(told(next));
    };

    return (
        <>
            <Card title={t('own_title')} className='zbot-own'>
                <div className='zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-4'>
                    {data.bot?.avatar && <img src={data.bot.avatar} alt='' className='zbot:size-10 zbot:shrink-0 zbot:rounded-lg zbot:object-cover' />}
                    <div className='zbot:min-w-0 zbot:flex-[1_1_14rem]'>
                        <p className='zbot:flex zbot:items-center zbot:gap-2 zbot:font-medium'><Dot tone={tone} pulse={tone === 'wait'} /><bdi className='zbot:wrap-anywhere'>{data.bot?.name}</bdi></p>
                        <p className='zbot:mt-1 zbot:text-sm zbot-quiet'>{t(data.state === 'fine' ? (data.listening ? 'own_state_fine' : 'own_state_soon') : `own_state_${data.state}`, { chat: data.chat?.name ?? '' })}</p>
                    </div>
                    <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                        {(data.state === 'fine' || data.state === 'silent') && <Button size='small' isSecondary isLoading={busy} onClick={() => void work(async () => take(await checkOwn(server)), t('check_fine'))}>{t('check')}</Button>}
                        {data.open && <Button size='small' isSecondary={data.state !== 'token' && data.state !== 'other'} onClick={() => setShow('token')}>{t('new_token')}</Button>}
                        {(data.state === 'fine' || data.state === 'silent') && <Button size='small' isSecondary onClick={() => setShow('chat')}>{t('new_server')}</Button>}
                        <Button size='small' isSecondary onClick={() => setAway(true)}>{t('own_remove')}</Button>
                    </div>
                </div>
                {show && (
                    <div className='zbot-in zbot:mt-4 zbot:max-w-2xl zbot:border-t zbot:border-border zbot:pt-4'>
                        {show === 'token' ? <Token server={server} data={data} onData={take} onCancel={() => setShow(null)} /> : <Chat server={server} data={data} onData={take} onCancel={() => setShow(null)} />}
                    </div>
                )}
                {away && <Away server={server} onGone={onGone} onClose={() => setAway(false)} />}
            </Card>
            {places.data && (
                <>
                    <Card title={t('own_who')} className='zbot-own-who'>
                        <p className='zbot:mb-4 zbot:max-w-2xl zbot:text-sm zbot:text-pretty zbot-quiet'>{t('own_who_about')}</p>
                        <form
                            className='zbot:grid zbot:gap-5'
                            onSubmit={(event) => {
                                event.preventDefault();
                                void work(async () => take(await saveOwnLimits(server, now)), t('saved'));
                            }}
                        >
                            <div className='zbot:grid zbot:gap-5 zbot:md:grid-cols-3'>
                                <Field label={t('roles')} htmlFor={`${id}-roles`}>
                                    <Select multiple id={`${id}-roles`} value={now.roles} onChange={(roles) => setNow({ ...now, roles: roles.map(String) })} options={options(places.data.roles, now.roles)} placeholder={t('roles_all')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                                </Field>
                                <Field label={t('channels')} htmlFor={`${id}-channels`}>
                                    <Select multiple id={`${id}-channels`} value={now.channels} onChange={(channels) => setNow({ ...now, channels: channels.map(String) })} options={options(places.data.channels, now.channels, '#')} placeholder={t('channels_all')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                                </Field>
                                <Field label={t('own_language')} htmlFor={`${id}-language`}>
                                    <Select id={`${id}-language`} value={now.language} onChange={(language) => setNow({ ...now, language: String(language) })} options={Object.entries(languages).map(([value, label]) => ({ value, label, textLabel: label }))} />
                                </Field>
                            </div>
                            <details open={Object.values(data.rules).some((rule) => !rule.on || rule.roles.length > 0 || rule.channels.length > 0)}>
                                <summary className='zbot:cursor-pointer zbot:py-2 zbot:text-sm zbot-quiet'>{t('own_single')}</summary>
                                <CommandList rules={now.rules} places={places.data} onChange={(rules) => setNow({ ...now, rules })} />
                            </details>
                            <div><Button type='submit' isLoading={busy} disabled={same(now, told(data))}>{t('save')}</Button></div>
                        </form>
                    </Card>
                    <Posts own={server} />
                </>
            )}
            {places.error && !places.data && <Card><Problem error={places.error} busy={places.isFetching} onAgain={() => void places.refetch()} /></Card>}
        </>
    );
}
