import { Button, Card, Spinner } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { getChoices, getPlaces, getRules, type State } from './api';
import { Owners, OwnBots } from './Look';
import { Problem } from './parts';
import RuleEditor, { type Editing } from './RuleEditor';
import RuleList from './RuleList';
import { useWords } from './words';

const sets = ['new_servers', 'trouble', 'team'] as const;

export default function Messages({ state, onState }: { state: State; onState: (state: State) => void }) {
    const { t } = useWords();
    const client = useQueryClient();
    const [open, setOpen] = useState<Editing | null>(null);
    const rules = useQuery({ queryKey: ['zbot', 'rules'], queryFn: getRules, refetchInterval: 60_000 });
    const choices = useQuery({ queryKey: ['zbot', 'choices'], queryFn: getChoices, staleTime: 60_000 });
    const places = useQuery({ queryKey: ['zbot', 'places'], queryFn: getPlaces, staleTime: 30_000 });
    const changed = () => void client.invalidateQueries({ queryKey: ['zbot', 'rules'] });
    const broken = [rules, choices].find((one) => one.error && !one.data);

    return (
        <>
            <Card title={t('messages_title')} className='zbot-messages' actions={<Button size='small' disabled={!choices.data} onClick={() => setOpen({ rule: null })}>{t('rule_add')}</Button>}>
                <p className='zbot:mb-4 zbot:max-w-3xl zbot:text-sm zbot:text-pretty zbot-quiet'>{t('messages_about')}</p>
                {broken ? (
                    <Problem error={broken.error} busy={broken.isFetching} onAgain={() => void broken.refetch()} />
                ) : !rules.data || !choices.data ? (
                    <Spinner centered />
                ) : (
                    <>
                        {rules.data.length === 0 && <p className='zbot:mb-3 zbot:text-sm zbot:font-medium'>{t('rules_none')}</p>}
                        <div className='zbot:mb-4 zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-2'>
                            <span className='zbot:text-sm zbot-quiet'>{t('sets_title')}</span>
                            {sets.map((set) => (
                                <Button key={set} size='small' isSecondary onClick={() => setOpen({ rule: null, events: choices.data.sets[set], name: t(`set_${set}`) })}>{t(`set_${set}`)}</Button>
                            ))}
                        </div>
                        <RuleList names={choices.data.names} rules={rules.data} channels={places.data?.channels ?? []} onEdit={(rule) => setOpen({ rule })} onChanged={changed} />
                    </>
                )}
                {open && choices.data && <RuleEditor {...open} groups={choices.data.groups} choices={choices.data} channels={places.data?.channels ?? []} roles={places.data?.roles ?? []} onSaved={changed} onClose={() => setOpen(null)} />}
            </Card>
            {/* Owners of servers write through the first bot, and bots of servers are a matter of the whole panel. */}
            {state.which === null && <Owners state={state} onState={onState} />}
            {state.which === null && <OwnBots state={state} onState={onState} />}
        </>
    );
}
