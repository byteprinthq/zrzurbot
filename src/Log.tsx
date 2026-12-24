import { Button, Card, Spinner } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { clearLog, getLog, type LogEntry, retryLog } from './api';
import { Dot, Problem, Sure, type Tone, useWork } from './parts';
import { ago, useWords } from './words';

const tones: Record<LogEntry['state'], Tone> = { sent: 'good', waiting: 'wait', failed: 'bad' };
const filters = ['all', 'failed', 'waiting'] as const;

export default function Log() {
    const { t, locale } = useWords();
    const client = useQueryClient();
    const { busy, work } = useWork();
    const [only, setOnly] = useState<(typeof filters)[number]>('all');
    const [page, setPage] = useState(1);
    const [sure, setSure] = useState(false);
    const [retried, setRetried] = useState<number | null>(null);
    const { data, error, refetch, isFetching } = useQuery({ queryKey: ['zbot', 'log', only, page], queryFn: () => getLog(page, only), refetchInterval: 15_000, placeholderData: (before) => before });
    const reload = () => client.invalidateQueries({ queryKey: ['zbot', 'log'] });
    const what = (one: LogEntry) => (one.title ? one.title : one.kind === 'command' ? t('log_command', { name: one.event, who: one.who ?? '?' }) : one.event === 'test' ? t('log_test') : t(`evn_${one.event}`));

    return (
        <Card title={t('log_title')} className='zbot-log' actions={<Button size='small' isSecondary disabled={!data?.total} onClick={() => setSure(true)}>{t('log_clear')}</Button>}>
            <p className='zbot:mb-4 zbot:text-sm zbot-quiet'>{t('log_about')}</p>
            <div className='zbot:mb-3 zbot:flex zbot:flex-wrap zbot:gap-2'>
                {filters.map((one) => (
                    <button key={one} type='button' aria-pressed={only === one} className='zbot-tab' onClick={() => { setOnly(one); setPage(1); }}>{t(`log_${one}`)}</button>
                ))}
            </div>
            {error && !data ? (
                <Problem error={error} busy={isFetching} onAgain={() => void refetch()} />
            ) : !data ? (
                <Spinner centered />
            ) : data.entries.length === 0 ? (
                <p className='zbot:text-sm'>{t('log_none')}</p>
            ) : (
                <ul className='zbot:grid'>
                    {data.entries.map((one) => (
                        <li key={one.id} className='zbot-entry zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-x-4 zbot:gap-y-2 zbot:border-t zbot:border-border zbot:py-3'>
                            <div className='zbot:min-w-0 zbot:flex-[1_1_18rem]'>
                                <p className='zbot:flex zbot:items-baseline zbot:gap-2 zbot:text-sm zbot:font-medium'>
                                    <Dot tone={tones[one.state]} />
                                    <span className='zbot:min-w-0 zbot:wrap-anywhere'>{what(one)} <bdi className='zbot:font-normal zbot-quiet'>{one.server ?? one.subject}</bdi></span>
                                </p>
                                <p className='zbot:mt-1 zbot:flex zbot:flex-wrap zbot:gap-x-4 zbot:ps-4 zbot:text-xs zbot-quiet'>
                                    <span>{t(`state_${one.state}`)}{one.at && <> <time dateTime={one.at}>{ago(one.at, locale)}</time></>}</span>
                                    {one.rule && <span>{t('log_to', { name: one.rule })}</span>}
                                    {one.reason && <span>{one.why ?? t(`reason_${one.reason}`)}</span>}
                                    {one.due && one.tries > 0 && <span>{t('log_next', { when: ago(one.due, locale) })}</span>}
                                </p>
                            </div>
                            {one.kind !== 'command' && one.state === 'failed' && one.event !== 'test' && (
                                <Button size='small' isSecondary isLoading={busy && retried === one.id} onClick={() => { setRetried(one.id); void work(async () => { await retryLog(one.id); await reload(); }); }}>{t('log_retry')}</Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {data && data.pages > 1 && (
                <div className='zbot:flex zbot:items-center zbot:justify-center zbot:gap-3 zbot:pt-3'>
                    <Button size='small' isSecondary disabled={page <= 1} onClick={() => setPage(page - 1)}>{t('previous')}</Button>
                    <span className='zbot:text-sm zbot:tabular-nums'>{page} / {data.pages}</span>
                    <Button size='small' isSecondary disabled={page >= data.pages} onClick={() => setPage(page + 1)}>{t('next')}</Button>
                </div>
            )}
            {sure && <Sure title={t('log_clear_ask')} text={t('log_clear_text')} yes={t('log_clear')} busy={busy} onClose={() => setSure(false)} onYes={() => void work(async () => { await clearLog(); setPage(1); await reload(); }).then(() => setSure(false))} />}
        </Card>
    );
}
