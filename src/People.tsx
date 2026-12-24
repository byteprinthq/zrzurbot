import { Button, Card, Spinner } from '@pterodactyl/sdk';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { cutLink, getLinks, type Person } from './api';
import { Problem, Sure, useWork } from './parts';
import { ago, useWords } from './words';

export default function People() {
    const { t, locale } = useWords();
    const { busy, work } = useWork();
    const [page, setPage] = useState(1);
    const [away, setAway] = useState<Person | null>(null);
    const { data, error, isFetching, refetch } = useQuery({ queryKey: ['zbot', 'links', page], queryFn: () => getLinks(page), placeholderData: keepPreviousData });

    return (
        <Card title={t('people')} className='zbot-people'>
            <p className='zbot:mb-4 zbot:text-sm zbot-quiet'>{t('people_about')}</p>
            {error && !data ? (
                <Problem error={error} busy={isFetching} onAgain={() => void refetch()} />
            ) : !data ? (
                <Spinner centered />
            ) : data.total === 0 ? (
                <p className='zbot:text-sm'>{t('people_none')}</p>
            ) : (
                <ul className='zbot:grid'>
                    {data.links.map((person) => (
                        <li key={person.id} className='zbot-person zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-x-4 zbot:gap-y-2 zbot:border-t zbot:border-border zbot:py-3 zbot:last:pb-0'>
                            <div className='zbot:min-w-0 zbot:flex-[1_1_14rem]'>
                                <p className='zbot:flex zbot:flex-wrap zbot:gap-x-2 zbot:text-sm'>
                                    <bdi className='zbot:font-medium zbot:wrap-anywhere'>{person.user}</bdi>
                                    <bdi title={person.zrzur} className='zbot:wrap-anywhere zbot-quiet'>@{person.name}</bdi>
                                </p>
                                <p className='zbot:mt-1 zbot:text-xs zbot-quiet'>{person.used ? t('used', { time: ago(person.used, locale) }) : t('unused')}</p>
                            </div>
                            <Button size='small' isSecondary onClick={() => setAway(person)}>{t('unlink')}</Button>
                        </li>
                    ))}
                </ul>
            )}
            {data && data.pages > 1 && (
                <div className='zbot:mt-4 zbot:flex zbot:items-center zbot:justify-end zbot:gap-3'>
                    <span className='zbot:text-xs zbot:tabular-nums zbot-quiet'><bdi>{page} / {data.pages}</bdi></span>
                    <Button size='small' isSecondary disabled={page <= 1} onClick={() => setPage(page - 1)}>{t('previous')}</Button>
                    <Button size='small' isSecondary disabled={page >= data.pages} onClick={() => setPage(page + 1)}>{t('next')}</Button>
                </div>
            )}
            {away && (
                <Sure
                    title={t('unlink_ask', { name: away.user ?? `@${away.name}` })}
                    text={t('unlink_text')}
                    yes={t('unlink')}
                    busy={busy}
                    onClose={() => setAway(null)}
                    onYes={() => void work(async () => { await cutLink(away.id); await refetch(); }).then((gone) => gone && setAway(null))}
                />
            )}
        </Card>
    );
}
