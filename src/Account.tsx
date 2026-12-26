import { Alert, Button, Card, Input, PageContentBlock, PageHeading, Spinner, toast, useCurrentUser } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { type FormEvent, useId, useState } from 'react';
import { agree, back, getMine, look, type Mine, unlink } from './api';
import Notify from './Notify';
import { dropCode, readCode } from './code';
import { Dot, Problem, Sure, useWork } from './parts';
import { ago, useWords } from './words';

export default function Account() {
    const { t, locale, dir, ready } = useWords();
    const client = useQueryClient();
    const [code, setCode] = useState(readCode);
    const { busy, work } = useWork();
    const [sure, setSure] = useState(false);
    const leave = () => {
        dropCode();
        setCode(null);
    };
    const { data, error, isFetching, refetch } = useQuery({ queryKey: ['zbot', 'mine'], queryFn: getMine });
    const set = (mine: Mine) => client.setQueryData(['zbot', 'mine'], mine);

    if (!ready) return <Spinner centered />;
    return (
        <PageContentBlock title={t('my_title')}>
            <div className='zbot-root zbot:grid zbot:gap-4' dir={dir}>
            <PageHeading title={t('my_title')} description={data?.bot ? t('my_about', { server: data.bot.server }) : undefined} />
            <Card className='zbot-mine zbot-in zbot:max-w-2xl'>
                {error && !data ? (
                    <Problem error={error} busy={isFetching} onAgain={() => void refetch()} />
                ) : !data ? (
                    <Spinner centered />
                ) : code && data.bot ? (
                    <Agree code={code} linked={data.link?.by === 'bot'} onDone={(mine) => { set(mine); void client.invalidateQueries({ queryKey: ['zbot', 'notify'] }); leave(); toast.success(t('linked')); }} onLeave={leave} />
                ) : data.link ? (
                    <div className='zbot:flex zbot:flex-wrap zbot:items-center zbot:justify-between zbot:gap-4'>
                        <div className='zbot:min-w-0'>
                            <p className='zbot:flex zbot:items-center zbot:gap-2 zbot:font-medium'><Dot tone='good' /><bdi className='zbot:wrap-anywhere'>@{data.link.name}</bdi></p>
                            {data.link.since && <p className='zbot:mt-1 zbot:text-sm zbot-quiet'>{t('my_since', { time: new Date(data.link.since).toLocaleDateString(locale, { day: 'numeric', month: 'long', year: 'numeric' }) })}. {data.link.used ? t('used', { time: ago(data.link.used, locale) }) : t('unused')}.</p>}
                            {data.link.by === 'signin' && <p className='zbot:mt-1 zbot:text-sm zbot-quiet'>{t('my_signin')}</p>}
                        </div>
                        <Button isSecondary onClick={() => setSure(true)}>{t('unlink')}</Button>
                    </div>
                ) : data.left ? (
                    <div className='zbot:grid zbot:justify-items-start zbot:gap-3'>
                        <p className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-sm'><Dot tone='none' />{t('my_left')}</p>
                        <Button isLoading={busy} onClick={() => void work(async () => set(await back()))}>{t('my_back')}</Button>
                    </div>
                ) : data.bot ? (
                    <>
                        <p className='zbot:flex zbot:items-center zbot:gap-2 zbot:font-medium'><Dot tone='none' />{t('my_how')}</p>
                        <p className='zbot:mt-1 zbot:text-sm zbot-quiet'>{t('my_how_text', { server: data.bot.server })}</p>
                    </>
                ) : (
                    <p className='zbot:text-sm'>{t('my_none')}</p>
                )}
            </Card>
            <Notify none={!!data && !data.bot} />
            {sure && data?.link && (
                <Sure title={t('unlink_ask', { name: `@${data.link.name}` })} text={t('unlink_text')} yes={t('unlink')} busy={busy} onClose={() => setSure(false)} onYes={() => void work(async () => { await unlink(); set({ ...data, link: null }); }, t('unlinked')).then((gone) => gone && setSure(false))} />
            )}
            </div>
        </PageContentBlock>
    );
}

function Agree({ code, linked, onDone, onLeave }: { code: string; linked: boolean; onDone: (mine: Mine) => void; onLeave: () => void }) {
    const { t } = useWords();
    const id = useId();
    const user = useCurrentUser();
    const { busy, work } = useWork();
    const [number, setNumber] = useState('');
    const { data, error, refetch } = useQuery({ queryKey: ['zbot', 'code', code], queryFn: () => look(code), retry: false, refetchOnWindowFocus: false, gcTime: 0 });
    const send = (event: FormEvent) => {
        event.preventDefault();
        // After three wrong numbers the link is over; looking again shows that.
        void work(async () => onDone(await agree(code, data?.known ? null : number))).then((good) => { if (!good) void refetch(); });
    };

    if (linked || error) {
        return (
            <div className='zbot:grid zbot:justify-items-start zbot:gap-4'>
                <Alert type='warning'>{t(linked ? 'no_yours' : 'no_over')}</Alert>
                <Button isSecondary onClick={onLeave}>{t('step_done')}</Button>
            </div>
        );
    }
    if (!data) return <Spinner centered />;
    return (
        <form onSubmit={send} className='zbot-agree zbot:grid zbot:gap-5'>
            <h2 className='zbot:text-lg zbot:font-semibold'>{t('agree')}</h2>
            <dl className='zbot:grid zbot:gap-4 zbot:sm:grid-cols-2'>
                <div className='zbot:min-w-0'>
                    <dt className='zbot:text-xs zbot-quiet'>{t('agree_who')}</dt>
                    <dd className='zbot:mt-1 zbot:font-medium zbot:wrap-anywhere'><bdi>@{data.name}</bdi></dd>
                    <dd className='zbot:mt-0.5 zbot:font-mono zbot:text-xs zbot:wrap-anywhere zbot-quiet'><bdi>{data.id}</bdi></dd>
                </div>
                <div className='zbot:min-w-0'>
                    <dt className='zbot:text-xs zbot-quiet'>{t('agree_panel')}</dt>
                    <dd className='zbot:mt-1 zbot:font-medium zbot:wrap-anywhere'><bdi>{user?.username}</bdi></dd>
                </div>
            </dl>
            <p className='zbot:text-sm zbot:text-pretty'>{t(data.known ? 'agree_known' : 'agree_text')}</p>
            {!data.known && <div className='zbot:grid zbot:max-w-60 zbot:gap-1.5'>
                <label htmlFor={id} className='zbot:text-sm zbot:font-medium'>{t('number')}</label>
                <Input id={id} dir='ltr' inputMode='numeric' autoComplete='one-time-code' maxLength={6} value={number} onValueChange={(value: string) => setNumber(value.replace(/\D/g, ''))} />
            </div>}
            {data.signin && <p className='zbot:text-sm zbot:text-pretty zbot-quiet'>{t('agree_signin', { name: data.signin })} <a href='/account' className='zbot-link'>{t('agree_signin_open')}</a></p>}
            <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                <Button type='submit' isLoading={busy} disabled={!data.known && number.length !== 6}>{t('agree_yes')}</Button>
                <Button type='button' isSecondary disabled={busy} onClick={onLeave}>{t('cancel')}</Button>
            </div>
        </form>
    );
}
