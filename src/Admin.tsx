import { Card, PageContentBlock, PageHeading, Spinner } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { getState, isDone, type State } from './api';
import Commands from './Commands';
import Limits from './Limits';
import Log from './Log';
import Look from './Look';
import Messages from './Messages';
import Overview from './Overview';
import { Problem } from './parts';
import People from './People';
import Posts from './Posts';
import Setup, { type Step, stepOf } from './Setup';
import { useWords } from './words';

const tabs = ['connection', 'commands', 'messages', 'cards', 'look', 'log'] as const;

export default function Admin() {
    const { t, dir, ready } = useWords();
    const client = useQueryClient();
    // A step somebody opened again, or null for the overview.
    const [step, setStep] = useState<Step | null>(null);
    const [seen, setSeen] = useState(false);
    const [tab, setTab] = useState<(typeof tabs)[number]>('connection');
    const { data, error, refetch, isFetching } = useQuery({
        queryKey: ['zbot', 'state'],
        queryFn: getState,
        // Zrzur's test arrives while the page is open.
        refetchInterval: (query) => (query.state.data && !isDone(query.state.data) && query.state.data.secret ? 3000 : 60_000),
    });
    const set = (state: State) => client.setQueryData(['zbot', 'state'], state);

    if (!ready || (!data && !error)) return <Spinner centered />;
    const guide = data && (step ?? (data.bot && data.server && (seen || isDone(data)) ? null : stepOf(data)));

    return (
        <PageContentBlock title={t('title')}>
            <div className='zbot-root' dir={dir}>
            <PageHeading title={t('title')} description={t('about')} />
            {!data ? (
                <Card><Problem error={error} busy={isFetching} onAgain={() => void refetch()} /></Card>
            ) : guide ? (
                <Setup state={data} step={guide} onState={set} onStep={setStep} onLeave={data.bot && data.server ? () => { setStep(null); setSeen(true); } : undefined} />
            ) : (
                <div className='zbot-page zbot:grid zbot:gap-4'>
                    <div role='tablist' className='zbot-tabs zbot:flex zbot:flex-wrap zbot:gap-2'>
                        {tabs.map((one) => (
                            <button key={one} type='button' role='tab' aria-selected={tab === one} className='zbot-tab' onClick={() => setTab(one)}>{t(`tab_${one}`)}</button>
                        ))}
                    </div>
                    <div key={tab} role='tabpanel' className='zbot-in zbot:grid zbot:gap-4'>
                        {tab === 'connection' && (
                            <>
                                <Overview state={data} onState={set} onStep={setStep} onGone={() => { setSeen(false); void client.resetQueries({ queryKey: ['zbot'] }); }} />
                                <People />
                            </>
                        )}
                        {tab === 'commands' && (
                            <>
                                <Commands rules={data.command_rules} onState={set} />
                                <Limits limits={data.limits} onState={set} />
                            </>
                        )}
                        {tab === 'messages' && <Messages state={data} onState={set} />}
                        {tab === 'cards' && <Posts />}
                        {tab === 'look' && <Look state={data} onState={set} />}
                        {tab === 'log' && <Log />}
                    </div>
                </div>
            )}
            </div>
        </PageContentBlock>
    );
}
