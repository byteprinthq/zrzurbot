import { Card, PageContentBlock, PageHeading, Spinner } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { getBots, getState, isDone, lookAt, type State } from './api';
import { Bots, ThisBot } from './Bots';
import Commands from './Commands';
import Home from './Home';
import Limits from './Limits';
import Log from './Log';
import Look, { Buyers } from './Look';
import Messages from './Messages';
import Notes, { OwnCommands } from './Notes';
import Overview from './Overview';
import { Problem } from './parts';
import People from './People';
import Posts from './Posts';
import Setup, { type Step, stepOf } from './Setup';
import Texts from './Texts';
import { useWords } from './words';

const tabs = ['connection', 'commands', 'messages', 'cards', 'look', 'log'] as const;

export default function Admin() {
    const [which, setWhich] = useState<number | null>(null);
    const client = useQueryClient();
    // Other pages use the same calls, and mean the first bot.
    useEffect(() => () => lookAt(null), []);
    const choose = (bot: number | null) => {
        lookAt(bot);
        // What was read about one bot is not shown for another.
        client.removeQueries({ queryKey: ['zbot'], predicate: ({ queryKey }) => !['state', 'bots', 'links'].includes(String(queryKey[1])) });
        setWhich(bot);
    };
    return <One key={which ?? 0} which={which} onChoose={choose} />;
}

function One({ which, onChoose }: { which: number | null; onChoose: (bot: number | null) => void }) {
    const { t, dir, ready } = useWords();
    const client = useQueryClient();
    // A step somebody opened again, or null for the overview.
    const [step, setStep] = useState<Step | null>(null);
    const [seen, setSeen] = useState(false);
    const [tab, setTab] = useState<(typeof tabs)[number]>('connection');
    const { data, error, refetch, isFetching } = useQuery({
        queryKey: ['zbot', 'state', which],
        queryFn: getState,
        // Zrzur's test arrives while the page is open.
        refetchInterval: (query) => (query.state.data && !isDone(query.state.data) && query.state.data.secret ? 3000 : 60_000),
    });
    // The answer says which bot it is about, so a late one never lands on another.
    const set = (state: State) => client.setQueryData(['zbot', 'state', state.which], state);
    const list = useQuery({ queryKey: ['zbot', 'bots'], queryFn: getBots, refetchInterval: 60_000 });
    const bots = list.data?.bots ?? [];
    const changed = () => void client.invalidateQueries({ queryKey: ['zbot', 'bots'] });
    const added = (state: State) => { set(state); changed(); onChoose(state.which); };
    const gone = () => { client.removeQueries({ queryKey: ['zbot', 'state', which] }); changed(); onChoose(null); };

    if (!ready || (!data && !error)) return <Spinner centered />;
    const guide = data && (step ?? (data.bot && data.server && (seen || isDone(data)) ? null : stepOf(data)));

    return (
        <PageContentBlock title={t('title')}>
            <div className='zbot-root' dir={dir}>
            <PageHeading title={t('title')} description={t('about')} />
            {bots.length > 0 && <Bots bots={bots} most={list.data?.most ?? 0} which={which} onChoose={onChoose} onAdded={added} />}
            {!data ? (
                <Card><Problem error={error} busy={isFetching} onAgain={() => void refetch()} /></Card>
            ) : guide ? (
                <Setup state={data} step={guide} onState={set} onStep={setStep} onLeave={which !== null && !data.server ? () => onChoose(null) : data.bot && data.server ? () => { setStep(null); setSeen(true); } : undefined} />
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
                                {isDone(data) && <Home state={data} onTab={setTab} />}
                                {which === null ? <><People />{data.buyers && <Buyers state={data} onState={set} />}</> : <ThisBot state={data} bots={bots} onState={set} onChanged={changed} onGone={gone} />}
                            </>
                        )}
                        {tab === 'commands' && (
                            <>
                                <Commands rules={data.command_rules} people={data.command_people} onState={set} />
                                <OwnCommands />
                                {data.studio && <p className='zbot:text-sm zbot:text-pretty zbot-quiet'>{t('studio')}</p>}
                                <Limits limits={data.limits} onState={set} />
                            </>
                        )}
                        {tab === 'messages' && <Messages state={data} onState={set} />}
                        {tab === 'cards' && (
                            <>
                                <Notes />
                                <Posts />
                            </>
                        )}
                        {tab === 'look' && (
                            <>
                                <Look state={data} onState={set} />
                                <Texts language={data.language} />
                            </>
                        )}
                        {tab === 'log' && <Log />}
                    </div>
                </div>
            )}
            </div>
        </PageContentBlock>
    );
}
