import { Alert, Button, Card, PageContentBlock, PageHeading, Spinner, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { getOwner } from './api';
import { Problem } from './parts';
import RuleEditor, { type Editing } from './RuleEditor';
import RuleList from './RuleList';
import { useWords } from './words';

/** Messages about this one server, set by its own people. */
export default function Server() {
    const { t, dir, ready } = useWords();
    const uuid = useCurrentServerRequired().attributes.uuid;
    const client = useQueryClient();
    const [open, setOpen] = useState<Editing | null>(null);
    const { data, error, refetch, isFetching } = useQuery({ queryKey: ['zbot', 'owner', uuid], queryFn: () => getOwner(uuid), refetchInterval: 60_000 });
    const changed = () => void client.invalidateQueries({ queryKey: ['zbot', 'owner', uuid] });

    if (!ready || (!data && !error)) return <Spinner centered />;
    const why = data && (data.limit === 0 || !data.ready ? 'server_off' : !data.linked ? 'server_not_linked' : data.channels.length === 0 ? 'server_no_channel' : null);

    return (
        <PageContentBlock title={t('server_title')}>
            <div className='zbot-root' dir={dir}>
                <PageHeading title={t('server_title')} description={t('server_about')} />
                {!data ? (
                    <Card><Problem error={error} busy={isFetching} onAgain={() => void refetch()} /></Card>
                ) : (
                    <div className='zbot-page zbot-in zbot:grid zbot:gap-4'>
                        {why && <Alert type='info'>{t(why)}</Alert>}
                        {data.limit > 0 && (
                            <Card title={t('messages_title')} className='zbot-messages' actions={<Button size='small' disabled={!!why || data.rules.length >= data.limit} onClick={() => setOpen({ rule: null, name: t('server_title') })}>{t('rule_add')}</Button>}>
                                <p className='zbot:mb-3 zbot:text-sm zbot-quiet zbot:tabular-nums'>{t('server_limit', { count: data.rules.length, most: data.limit })}</p>
                                {data.rules.length === 0 && <p className='zbot:text-sm'>{t('rules_none')}</p>}
                                <RuleList server={uuid} rules={data.rules} channels={data.channels} onEdit={(rule) => setOpen({ rule })} onChanged={changed} />
                            </Card>
                        )}
                        {open && <RuleEditor {...open} server={uuid} groups={data.groups} channels={data.channels} onSaved={changed} onClose={() => setOpen(null)} />}
                    </div>
                )}
            </div>
        </PageContentBlock>
    );
}
