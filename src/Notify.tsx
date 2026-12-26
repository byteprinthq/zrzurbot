import { Alert, Button, Card, Checkbox, LinkButton, Spinner } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { getNotify, saveNotify, sendTest, startConnect, startNo, startYes, type Notify as Data } from './api';
import { Problem, useWork } from './parts';
import { useWords } from './words';

/** How somebody wants to hear from the panel: Zrzur, e-mail, both or neither. `none`: no bot is set up, so there is nothing to connect yet. */
export default function Notify({ none }: { readonly none: boolean }) {
    const { t, ready } = useWords();
    const client = useQueryClient();
    const { busy, work } = useWork();
    const [link, setLink] = useState('');
    const [open, setOpen] = useState<string | null>(null);
    const [changed, setChanged] = useState<Record<string, { zrzur: boolean; mail: boolean }>>({});
    const { data, error, isFetching, refetch } = useQuery({ queryKey: ['zbot', 'notify'], queryFn: getNotify, refetchInterval: (query) => query.state.data && !query.state.data.connected ? 3000 : false, refetchIntervalInBackground: true });
    if (!ready) return null;
    const all = data?.groups.flatMap((group) => group.kinds) ?? [];
    const value = (kind: Data['groups'][number]['kinds'][number]) => changed[kind.id] ?? { zrzur: kind.zrzur, mail: kind.mail };
    const save = () => void work(async () => {
        client.setQueryData(['zbot', 'notify'], await saveNotify(Object.fromEntries(all.map((kind) => [kind.id, value(kind)]))));
        setChanged({});
    }, t('saved'));
    const dirty = Object.keys(changed).length > 0;
    const answer = (send: () => Promise<Data>, done?: string) => void work(async () => {
        client.setQueryData(['zbot', 'notify'], await send());
        setLink('');
        void client.invalidateQueries({ queryKey: ['zbot', 'mine'] });
    }, done);

    return (
        <Card title={t('notify_title')} className='zbot-notify zbot-in zbot:max-w-2xl'>
            {error && !data ? (
                <Problem error={error} busy={isFetching} onAgain={() => void refetch()} />
            ) : !data ? (
                <Spinner centered />
            ) : (
                <div className='zbot:grid zbot:gap-5'>
                    {(data.connected || !none) && <p className='zbot:text-sm zbot:text-pretty zbot-quiet'>{t(!data.connected ? 'notify_connect' : data.chosen ? 'notify_about' : 'notify_ask')}</p>}
                    {data.closed && (
                        <Alert type='warning'>
                            <div className='zbot:grid zbot:justify-items-start zbot:gap-2'>
                                {t('notify_closed')}
                                <Button size='small' isSecondary isLoading={busy} onClick={() => answer(sendTest, t('test_sent'))}>{t('test_send')}</Button>
                            </div>
                        </Alert>
                    )}
                    {data.offer && (
                        <div role='status' className='zbot-offer zbot-in zbot:grid zbot:gap-3 zbot:rounded-md zbot:border zbot:border-primary zbot:p-4'>
                            <h3 className='zbot:text-base zbot:font-semibold'>{t('offer_title')}</h3>
                            <div className='zbot:flex zbot:min-w-0 zbot:items-center zbot:gap-3'>
                                {data.offer.avatar && <img src={data.offer.avatar} alt='' width={40} height={40} className='zbot:size-10 zbot:rounded-md zbot:object-cover' />}
                                <div className='zbot:min-w-0'>
                                    <p className='zbot:font-medium zbot:wrap-anywhere'><bdi>@{data.offer.name}</bdi></p>
                                    <p className='zbot:font-mono zbot:text-xs zbot:wrap-anywhere zbot-quiet'><bdi>{data.offer.id}</bdi></p>
                                </div>
                            </div>
                            <p className='zbot:text-sm zbot:text-pretty'>{t('offer_text')}</p>
                            <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                                <Button isLoading={busy} onClick={() => answer(() => startYes(data.offer!.id), t('linked'))}>{t('offer_yes')}</Button>
                                <Button isSecondary disabled={busy} onClick={() => answer(startNo)}>{t('offer_no')}</Button>
                            </div>
                        </div>
                    )}
                    {data.open && !data.offer && (data.closed || !data.connected) && (
                        <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                            {data.connected ? (
                                <LinkButton isSecondary href={data.open} target='_blank' rel='noreferrer'>{t('notify_open')}</LinkButton>
                            ) : link ? (
                                <LinkButton href={link} target='_blank' rel='noreferrer'>{t('notify_open')}</LinkButton>
                            ) : (
                                <Button isLoading={busy} onClick={() => void work(async () => setLink((await startConnect()).url))}>{t('notify_connect_now')}</Button>
                            )}
                        </div>
                    )}
                    {!data.connected && data.why_no_open && <p className='zbot:text-sm zbot-quiet'>{t(`no_open_${data.why_no_open}`)}</p>}
                    <div>
                        {data.groups.map((group) => {
                            const shown = open === group.group;
                            const on = group.kinds.filter((kind) => value(kind).zrzur || (kind.has_mail && value(kind).mail)).length;
                            return (
                                <div key={group.group} className='zbot:border-t zbot:border-border zbot:last:border-b'>
                                    <button type='button' className='zbot-fold' aria-expanded={shown} onClick={() => setOpen(shown ? null : group.group)}>
                                        <span className='zbot:flex-1 zbot:font-medium'>{t(`group_of_${group.group}`)}</span>
                                        <span className='zbot:text-xs zbot-quiet'>{t('notify_on', { on, all: group.kinds.length })}</span>
                                    </button>
                                    {shown && (
                                        <div role='group' aria-label={t(`group_of_${group.group}`)} className='zbot-in zbot:mb-2'>
                                            {group.kinds.map((kind) => (
                                                <div key={kind.id} className='zbot-kind zbot:flex zbot:min-h-10 zbot:flex-wrap zbot:items-center zbot:justify-between zbot:gap-x-4 zbot:border-t zbot:border-border zbot:py-1'>
                                                    <span className='zbot:min-w-0 zbot:flex-[1_1_12rem] zbot:text-sm zbot:wrap-anywhere'>{kind.name}</span>
                                                    <span className='zbot:grid zbot:grid-cols-[6rem_6rem] zbot:gap-2'>
                                                        {(['zrzur', ...(kind.has_mail ? ['mail'] as const : [])] as const).map((way) => (
                                                            <label key={way} className='zbot:flex zbot:min-h-10 zbot:items-center zbot:gap-2 zbot:text-sm'>
                                                                <Checkbox disabled={!data.connected} checked={value(kind)[way]} onChange={(on) => setChanged((now) => ({ ...now, [kind.id]: { ...value(kind), ...now[kind.id], [way]: on } }))} />
                                                                {t(`way_${way}`)}
                                                            </label>
                                                        ))}
                                                    </span>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                    {data.connected && <div><Button isLoading={busy} disabled={data.chosen && !dirty} onClick={save}>{t(data.chosen ? 'save' : 'notify_yes')}</Button></div>}
                </div>
            )}
        </Card>
    );
}
