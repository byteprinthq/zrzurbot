import { Button, Card, Checkbox, Dialog, Input, Select, Spinner, Switch } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useId, useState } from 'react';
import { findServers, type Named, type Post, postsApi, type What } from './api';
import { Dot, Field, Problem, Sure, type Tone, useWork } from './parts';
import { ago, useWords } from './words';
import { mark } from './mark';

const tones: Record<string, Tone> = { running: 'good', starting: 'wait', stopping: 'wait', offline: 'bad' };
const alerts = ['down', 'backup', 'disk'] as const;

/** `own`: the uuid of the server whose own bot writes them; without it the panel's bot. */
export default function Posts({ own }: { own?: string }) {
    const { t, locale } = useWords();
    const client = useQueryClient();
    const { busy, work } = useWork();
    const api = postsApi(own);
    const [open, setOpen] = useState<Post | 'new' | null>(null);
    const [away, setAway] = useState<Post | null>(null);
    const [again, setAgain] = useState<number | null>(null);
    const posts = useQuery({ queryKey: ['zbot', 'posts', own], queryFn: api.list, refetchInterval: 60_000 });
    const places = useQuery({ queryKey: own ? ['zbot', 'own', own, 'places'] : ['zbot', 'places'], queryFn: api.places, staleTime: 30_000 });
    const set = (next: Post[]) => client.setQueryData(['zbot', 'posts', own], next);
    const channel = (post: Post) => {
        const found = places.data?.channels.find(({ id }) => id === post.channel);
        return found ? `#${found.name}` : places.data ? t('no_channel') : '';
    };
    const what = (post: Post) => [post.card && t('brief_card'), post.alerts.includes('down') && t('brief_down'), post.alerts.includes('backup') && t('brief_backup'), post.alerts.includes('disk') && t('brief_disk')].filter((one) => one !== false);
    const problem = (post: Post) => t(post.problem === 'gone' ? 'problem_gone' : post.problem === 'forbidden' ? 'problem_forbidden' : 'problem_other');

    return (
        <Card title={t('posts')} className='zbot-posts' actions={<Button size='small' onClick={() => setOpen('new')}>{t('post_add')}</Button>}>
            <p className='zbot:mb-4 zbot:max-w-2xl zbot:text-sm zbot:text-pretty zbot-quiet'>{t('posts_about')}</p>
            {posts.error && !posts.data ? (
                <Problem error={posts.error} busy={posts.isFetching} onAgain={() => void posts.refetch()} />
            ) : !posts.data ? (
                <Spinner centered />
            ) : posts.data.length === 0 ? (
                <p className='zbot:text-sm'>{t('posts_none')}</p>
            ) : (
                <ul className='zbot:grid'>
                    {posts.data.map((post) => (
                        <li key={post.id} className='zbot-post zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-x-4 zbot:gap-y-3 zbot:border-t zbot:border-border zbot:py-3 zbot:last:pb-0'>
                            <div className='zbot:min-w-0 zbot:flex-[1_1_16rem]'>
                                <p className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-sm zbot:font-medium'>
                                    <Dot tone={(post.state && tones[post.state]) || 'none'} />
                                    <span className='zbot:min-w-0 zbot:wrap-anywhere'>
                                        {!own && <><bdi>{post.server.name}</bdi>{'  '}</>}
                                        <bdi className={own ? '' : 'zbot:font-normal zbot-quiet'}>{channel(post)}</bdi>
                                    </span>
                                </p>
                                <ul className='zbot:mt-1 zbot:flex zbot:flex-wrap zbot:gap-x-4 zbot:ps-4 zbot:text-xs zbot-quiet' title={post.shown ? ago(post.shown, locale) : undefined}>
                                    {what(post).map((one) => <li key={one}>{one}</li>)}
                                </ul>
                                {post.problem && <p className='zbot:mt-1 zbot:flex zbot:items-center zbot:gap-2 zbot:text-xs'><Dot tone='bad' />{problem(post)}</p>}
                            </div>
                            <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                                {post.problem && <Button size='small' isLoading={busy && again === post.id} onClick={() => { setAgain(post.id); void work(async () => set(await api.again(post.id))); }}>{t('post_again')}</Button>}
                                <Button size='small' isSecondary onClick={() => setOpen(post)}>{t('change')}</Button>
                                <Button size='small' isSecondary onClick={() => setAway(post)}>{t('remove')}</Button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {open && <Edit own={own} post={open === 'new' ? null : open} channels={places.data?.channels ?? []} onSaved={set} onClose={() => setOpen(null)} />}
            {away && (
                <Sure
                    title={t('post_remove_ask')}
                    text={t('post_remove_text')}
                    yes={t('remove')}
                    busy={busy}
                    onClose={() => setAway(null)}
                    onYes={() => void work(async () => { await api.remove(away.id); await posts.refetch(); }).then((gone) => gone && setAway(null))}
                />
            )}
        </Card>
    );
}

function Edit({ own, post, channels, onSaved, onClose }: { own?: string; post: Post | null; channels: Named[]; onSaved: (posts: Post[]) => void; onClose: () => void }) {
    const { t, dir } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const api = postsApi(own);
    const [search, setSearch] = useState('');
    const [server, setServer] = useState<Named | null>(null);
    const [channel, setChannel] = useState<string | null>(null);
    const [what, setWhat] = useState<What>(post ? { card: post.card, address: post.address, every: post.every, alerts: post.alerts } : { card: true, address: false, every: 5, alerts: ['down', 'backup', 'disk'] });
    const { data } = useQuery({ queryKey: ['zbot', 'servers', search], queryFn: () => findServers(search), enabled: !post && !own, placeholderData: (before) => before });
    const found = [...(server && !data?.some((one) => one.id === server.id) ? [server] : []), ...(data ?? [])];
    const names = { down: t('alert_down'), backup: t('alert_backup'), disk: t('alert_disk') };
    const save = () => work(async () => onSaved(post ? await api.change(post.id, what) : await api.add(server?.id ?? '', channel ?? '', what)), t('saved')).then((good) => good && onClose());

    return (
        <Dialog open onClose={onClose} title={t(post ? 'post_change' : 'post_new')} preventExternalClose={busy} hideCloseIcon>
            <div dir={dir} ref={mark} className='zbot-dialog zbot:grid zbot:gap-4'>
                {!post && (
                    <>
                        {!own && <Field label={t('post_server')} htmlFor={`${id}-server`}>
                            <Select
                                id={`${id}-server`}
                                value={server?.id}
                                onChange={(value) => setServer(found.find((one) => one.id === value) ?? null)}
                                onSearchChange={setSearch}
                                options={found.map((one) => ({ value: one.id, label: one.name, textLabel: one.name }))}
                                placeholder={t('choose')}
                                searchPlaceholder={t('search')}
                                emptyMessage={t('none_found')}
                            />
                        </Field>}
                        <Field label={t('post_channel')} htmlFor={`${id}-channel`}>
                            <Select
                                id={`${id}-channel`}
                                value={channel}
                                onChange={(value) => setChannel(String(value))}
                                options={channels.map((one) => ({ value: one.id, label: `#${one.name}`, textLabel: `#${one.name}` }))}
                                placeholder={t('choose')}
                                searchPlaceholder={t('search')}
                                emptyMessage={t('none_found')}
                            />
                        </Field>
                    </>
                )}
                <Switch controlPosition='end' label={t('post_card')} description={t('post_card_text')} checked={what.card} onChange={(card) => setWhat({ ...what, card })} />
                {what.card && <div className='zbot-in zbot:grid zbot:gap-4'><Switch controlPosition='end' label={t('post_address')} checked={what.address} onChange={(address) => setWhat({ ...what, address })} />
                    <Field label={t('post_every')} htmlFor={`${id}-every`}><Input id={`${id}-every`} type='number' min={1} max={60} value={what.every} onChange={(event) => setWhat({ ...what, every: Math.min(60, Math.max(1, Number(event.target.value) || 1)) })} /></Field></div>}
                <div className='zbot:border-t zbot:border-border zbot:pt-2'>
                    {alerts.map((alert) => (
                        <label key={alert} htmlFor={`${id}-${alert}`} className='zbot:flex zbot:min-h-10 zbot:cursor-pointer zbot:items-center zbot:gap-3 zbot:text-sm'>
                            <Checkbox id={`${id}-${alert}`} checked={what.alerts.includes(alert)} onChange={(on) => setWhat({ ...what, alerts: alerts.filter((one) => (one === alert ? on : what.alerts.includes(one))) })} />
                            {names[alert]}
                        </label>
                    ))}
                </div>
            </div>
            <Dialog.Footer>
                <Button isSecondary disabled={busy} onClick={onClose}>{t('cancel')}</Button>
                <Button isLoading={busy} disabled={(!post && ((!own && !server) || !channel)) || (!what.card && what.alerts.length === 0)} onClick={() => void save()}>{t(post ? 'save' : 'post_add')}</Button>
            </Dialog.Footer>
        </Dialog>
    );
}
