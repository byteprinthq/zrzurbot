import { Button, Card, LinkButton, Select, TextArea } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { type ReactNode, useId, useState } from 'react';
import { getHome, getNotes, getPlaces, type HomeData, type NoteButton, saveNote, type State } from './api';
import { options } from './Limits';
import { Entry } from './Log';
import { Dot, Field, useWork } from './parts';
import { useWords } from './words';

export type Place = 'connection' | 'commands' | 'messages' | 'cards' | 'log';

/** The first thing on the page: what is still to be done, what is broken, what was sold, and what the bot did last. */
export default function Home({ state, onTab }: { state: State; onTab: (tab: Place) => void }) {
    const { t } = useWords();
    const { data } = useQuery({ queryKey: ['zbot', 'home'], queryFn: getHome, refetchInterval: 60_000 });
    if (!data) return null;
    const begins = !data.begin.post || data.begin.products === false;

    return (
        <>
            {begins && <Begin state={state} home={data} />}
            {data.problems.length > 0 && (
                <Card title={t('home_problems')} className='zbot-problems'>
                    <ul className='zbot:grid'>
                        {data.problems.map((one, at) => (
                            <li key={at} className='zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-x-4 zbot:gap-y-2 zbot:border-t zbot:border-border zbot:py-3 zbot:first:border-t-0 zbot:first:pt-0 zbot:last:pb-0'>
                                <p className='zbot:flex zbot:min-w-0 zbot:flex-[1_1_16rem] zbot:items-baseline zbot:gap-2 zbot:text-sm'>
                                    <Dot tone='bad' />
                                    <span className='zbot:min-w-0 zbot:wrap-anywhere'>{t(`home_bad_${one.kind}`, { name: one.name, count: one.name })}</span>
                                </p>
                                {one.kind !== 'buyers' && <Button size='small' isSecondary onClick={() => onTab(one.kind === 'failed' ? 'log' : 'cards')}>{t('home_look')}</Button>}
                            </li>
                        ))}
                    </ul>
                </Card>
            )}
            {data.shop && data.shop.products > 0 && (
                <Card title={t('home_shop')} className='zbot-shop' actions={<LinkButton size='small' isSecondary href='/panel/shop'>{t('home_shop_open')}</LinkButton>}>
                    <dl className='zbot:grid zbot:grid-cols-2 zbot:gap-x-6 zbot:gap-y-4 zbot:lg:grid-cols-4'>
                        <Number name={t('home_today')}><bdi>{data.shop.today}</bdi></Number>
                        <Number name={t('home_month')}><bdi>{data.shop.month}</bdi></Number>
                        <Number name={t('home_ending')}><bdi>{data.shop.ending}</bdi></Number>
                        <Number name={t('home_requests')}>{data.shop.requests > 0 && <Dot tone='wait' />}<bdi>{data.shop.requests}</bdi></Number>
                    </dl>
                    {!data.shop.open && <p className='zbot:mt-4 zbot:flex zbot:items-center zbot:gap-2 zbot:text-sm'><Dot tone='wait' />{t('home_closed')}</p>}
                </Card>
            )}
            {data.last.length > 0 && (
                <Card title={t('home_last')} className='zbot-last' actions={<Button size='small' isSecondary onClick={() => onTab('log')}>{t('home_all')}</Button>}>
                    <ul className='zbot:grid'>
                        {data.last.map((one) => <li key={one.id} className='zbot-entry zbot:flex zbot:border-t zbot:border-border zbot:py-3 zbot:first:border-t-0 zbot:first:pt-0 zbot:last:pb-0'><Entry one={one} /></li>)}
                    </ul>
                </Card>
            )}
        </>
    );
}

function Number({ name, children }: { name: string; children: ReactNode }) {
    return (
        <div className='zbot:min-w-0'>
            <dt className='zbot:text-xs zbot-quiet'>{name}</dt>
            <dd className='zbot:mt-1 zbot:flex zbot:items-center zbot:gap-2 zbot:text-xl zbot:font-semibold zbot:tabular-nums zbot:wrap-anywhere'>{children}</dd>
        </div>
    );
}

/** What is left after token and chat server: something to sell, and a message with buttons in a channel. */
function Begin({ state, home }: { state: State; home: HomeData }) {
    const { t } = useWords();
    const id = useId();
    const client = useQueryClient();
    const { busy, work } = useWork();
    const places = useQuery({ queryKey: ['zbot', 'places'], queryFn: getPlaces, staleTime: 30_000 });
    const notes = useQuery({ queryKey: ['zbot', 'notes'], queryFn: getNotes, staleTime: 30_000 });
    const [channel, setChannel] = useState('');
    const [own, setOwn] = useState<string | null>(null);
    const text = own ?? home.begin.text;
    const kinds = ((home.shop ? ['shop', 'orders', 'wallet', 'servers', 'link'] : ['servers', 'link', 'tickets', 'help']) as NoteButton['kind'][]).filter((kind) => notes.data?.kinds[kind]);
    const send = () => work(async () => {
        client.setQueryData(['zbot', 'notes'], await saveNote(null, {
            channel, title: state.server?.name ?? '', text, image: '', colour: '', roles: [], command: '', about: '', public: false, channels: [],
            buttons: kinds.map((kind, at) => ({ kind, label: '', style: at === 0 ? 'Primary' : 'Secondary', value: '' })),
        }));
        await client.invalidateQueries({ queryKey: ['zbot', 'home'] });
    }, t('begin_sent'));

    return (
        <Card title={t('begin_title')} className='zbot-begin'>
            <ol className='zbot:grid zbot:gap-6'>
                {home.begin.products !== null && (
                    <li className='zbot:grid zbot:gap-3'>
                        <h3 className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-sm zbot:font-medium'><Dot tone={home.begin.products ? 'good' : 'wait'} />{t(home.begin.products ? 'begin_product_done' : 'begin_product')}</h3>
                        {!home.begin.products && (
                            <div className='zbot:grid zbot:justify-items-start zbot:gap-3 zbot:ps-4'>
                                <p className='zbot:text-sm zbot-quiet'>{t('begin_product_text')}</p>
                                <LinkButton size='small' isSecondary href='/panel/shop'>{t('home_shop_open')}</LinkButton>
                            </div>
                        )}
                    </li>
                )}
                <li className='zbot:grid zbot:gap-3'>
                    <h3 className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-sm zbot:font-medium'><Dot tone={home.begin.post ? 'good' : 'wait'} />{t(home.begin.post ? 'begin_post_done' : 'begin_post')}</h3>
                    {!home.begin.post && (
                        <form className='zbot-beside zbot:ps-4' onSubmit={(event) => { event.preventDefault(); void send(); }}>
                            <div className='zbot:grid zbot:gap-4'>
                                <Field label={t('begin_where')} htmlFor={`${id}-channel`}>
                                    <Select id={`${id}-channel`} value={channel || undefined} onChange={(value) => setChannel(String(value))} options={options(places.data?.channels ?? [], [], '#')} placeholder={t('choose')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                                </Field>
                                <Field label={t('begin_words')} htmlFor={`${id}-text`} hint={t('begin_later')}>
                                    <TextArea id={`${id}-text`} rows={3} maxLength={1000} value={text} onChange={(event) => setOwn(event.target.value)} />
                                </Field>
                                <div><Button type='submit' isLoading={busy} disabled={!channel || !text.trim() || kinds.length === 0}>{t('begin_send')}</Button></div>
                            </div>
                            <div className='zbot-preview zbot:grid zbot:gap-2' translate='no' aria-hidden>
                                <strong className='zbot:text-sm zbot:wrap-anywhere'><bdi>{state.look.name || state.bot?.name}</bdi></strong>
                                <div className='zbot-embed' style={{ borderInlineStartColor: state.look.colour || 'var(--primary)' }}>
                                    <strong className='zbot:text-sm zbot:wrap-anywhere'><bdi>{state.server?.name}</bdi></strong>
                                    <span className='zbot:text-sm zbot:whitespace-pre-wrap zbot:wrap-anywhere'>{text}</span>
                                </div>
                                <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                                    {kinds.map((kind, at) => <span key={kind} className={`zbot-press zbot-paint-${at === 0 ? 'Primary' : 'Secondary'}`}>{notes.data?.kinds[kind]}</span>)}
                                </div>
                            </div>
                        </form>
                    )}
                </li>
            </ol>
        </Card>
    );
}
