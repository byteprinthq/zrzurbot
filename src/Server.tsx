import { Alert, Button, Card, PageContentBlock, PageHeading, Select, Spinner, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useId, useState } from 'react';
import { getOwner, getPlaces, openOwners } from './api';
import { options } from './Limits';
import OwnBot from './OwnBot';
import { Field, Problem, useWork } from './parts';
import { askAgain } from './plans';
import RuleEditor, { type Editing } from './RuleEditor';
import RuleList from './RuleList';
import { useWords } from './words';

/** The bot of this server, and what it tells by itself. Set up by the people of the server. */
export default function Server() {
    const { t, dir, ready } = useWords();
    const uuid = useCurrentServerRequired().attributes.uuid;
    const client = useQueryClient();
    const [open, setOpen] = useState<Editing | null>(null);
    const { data, error, refetch, isFetching } = useQuery({ queryKey: ['zbot', 'owner', uuid], queryFn: () => getOwner(uuid), refetchInterval: 60_000 });
    const changed = () => void client.invalidateQueries({ queryKey: ['zbot', 'owner', uuid] });

    if (!ready || (!data && !error)) return <Spinner centered />;
    const bot = !!data && data.may_bot && (data.own_open || data.own);
    const why = data && data.limit > 0 && (!data.own && !data.linked ? 'server_not_linked' : data.channels.length === 0 ? (data.own ? 'own_no_channel' : 'server_no_channel') : null);

    // While a bot of its own can still be connected, that is the one next step: no second box that only says what does not work yet.
    const quiet = bot && !data.own && !!why && data.rules.length === 0;

    return (
        <PageContentBlock title={t('server_title')}>
            <div className='zbot-root' dir={dir}>
                <PageHeading title={t('server_title')} description={t('server_about')} />
                {!data ? (
                    <Card><Problem error={error} busy={isFetching} onAgain={() => void refetch()} /></Card>
                ) : (
                    <div className='zbot-page zbot-in zbot:grid zbot:gap-4'>
                        {bot && <OwnBot server={uuid} onChanged={() => { changed(); askAgain(); }} />}
                        {data.limit > 0 && !quiet && (
                            <Card title={t('messages_title')} className='zbot-messages' actions={<Button size='small' disabled={!!why || data.rules.length >= data.limit} onClick={() => setOpen({ rule: null, name: t('messages_title') })}>{t('rule_add')}</Button>}>
                                <p className='zbot:mb-3 zbot:text-sm zbot-quiet zbot:tabular-nums'>{t('server_limit', { count: data.rules.length, most: data.limit })}</p>
                                {why && <div className='zbot:mb-3'><Alert type='info'>{t(why)}</Alert></div>}
                                {data.rules.length === 0 && !why && <p className='zbot:text-sm'>{t('rules_none')}</p>}
                                <RuleList
                                    server={uuid}
                                    rules={data.rules}
                                    channels={[...data.channels, ...data.panel_channels]}
                                    other={(rule) => data.own && !data.rules.find((one) => one.id === rule.id)?.own}
                                    onEdit={(rule) => setOpen({ rule })}
                                    onChanged={changed}
                                />
                            </Card>
                        )}
                        {data.switch && !data.own && <SwitchOn chosen={data.channels_open} onDone={() => { changed(); askAgain(); }} />}
                        {!bot && data.limit === 0 && !data.switch && <Card><p className='zbot:text-sm'>{t('server_nothing')}</p></Card>}
                        {open && (
                            <RuleEditor
                                {...open}
                                server={uuid}
                                groups={data.groups}
                                channels={data.own && open.rule && !data.rules.find((one) => one.id === open.rule?.id)?.own ? data.panel_channels : data.channels}
                                onSaved={changed}
                                onClose={() => setOpen(null)}
                            />
                        )}
                    </div>
                )}
            </div>
        </PageContentBlock>
    );
}

/** For administrators: messages by the panel's bot are off, and can be switched on right here. */
function SwitchOn({ chosen, onDone }: { chosen: string[]; onDone: () => void }) {
    const { t } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [channels, setChannels] = useState(chosen);
    const { data, error, isFetching, refetch } = useQuery({ queryKey: ['zbot', 'places'], queryFn: getPlaces, staleTime: 30_000 });

    return (
        <Card title={t('switch_title')} className='zbot-switch'>
            <p className='zbot:mb-4 zbot:max-w-2xl zbot:text-sm zbot:text-pretty zbot-quiet'>{t('switch_about')}</p>
            {error && !data ? (
                <Problem error={error} busy={isFetching} onAgain={() => void refetch()} />
            ) : !data ? (
                <Spinner centered />
            ) : (
                <form
                    className='zbot:grid zbot:max-w-xl zbot:gap-4'
                    onSubmit={(event) => {
                        event.preventDefault();
                        void work(async () => { await openOwners(channels); onDone(); }, t('saved'));
                    }}
                >
                    <Field label={t('owners_channels')} htmlFor={id} hint={t('owners_about')}>
                        <Select multiple id={id} value={channels} onChange={(next) => setChannels(next.map(String))} options={options(data.channels, channels, '#')} placeholder={t('choose')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                    </Field>
                    <div><Button type='submit' isLoading={busy} disabled={channels.length === 0}>{t('switch_yes')}</Button></div>
                </form>
            )}
        </Card>
    );
}
