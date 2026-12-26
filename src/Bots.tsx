import { Alert, Button, Card, Dialog, Input, Select, Switch } from '@pterodactyl/sdk';
import { type FormEvent, useId, useState } from 'react';
import { addBot, type BotRow, changeBot, copyBot, disconnect, type State } from './api';
import { languages } from './Limits';
import { Dot, Field, Sure, type Tone, useWork } from './parts';
import { useWords } from './words';
import { mark } from './mark';

const tones: Record<BotRow['state'], Tone> = { online: 'good', silent: 'wait', unfinished: 'wait', off: 'none', token: 'bad', other: 'bad' };

const called = (bot: BotRow) => bot.label || bot.name;

/** All bots of the panel, one beside the other. What stands below is about the chosen one. */
export function Bots({ bots, most, which, onChoose, onAdded }: { bots: BotRow[]; most: number; which: number | null; onChoose: (id: number | null) => void; onAdded: (state: State) => void }) {
    const { t } = useWords();
    const [adding, setAdding] = useState(false);

    return (
        <div className='zbot-bots zbot:mb-4 zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-2'>
            {bots.length > 1 && bots.map((bot) => (
                <button key={bot.id ?? 0} type='button' aria-pressed={bot.id === which} className='zbot-tab zbot-bot' onClick={() => onChoose(bot.id)}>
                    <span className='zbot:flex zbot:items-center zbot:gap-2'>
                        <Dot tone={tones[bot.state]} />
                        <bdi className='zbot:max-w-48 zbot:truncate'>{called(bot)}</bdi>
                    </span>
                    <span className='zbot:block zbot:text-start zbot:text-xs zbot:font-normal zbot-quiet'>{bot.state === 'online' ? (bot.fixed ? languages[bot.language as keyof typeof languages] : t('bot_every_language')) : t(bot.state === 'silent' ? 'connecting' : `bot_${bot.state}`)}</span>
                </button>
            ))}
            {bots.length <= most && <Button size='small' isSecondary onClick={() => setAdding(true)}>{t('bots_add')}</Button>}
            {adding && <Add onClose={() => setAdding(false)} onAdded={(state) => { setAdding(false); onAdded(state); }} />}
        </div>
    );
}

function Add({ onClose, onAdded }: { onClose: () => void; onAdded: (state: State) => void }) {
    const { t, dir } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [label, setLabel] = useState('');
    const [token, setToken] = useState('');
    const send = (event: FormEvent) => {
        event.preventDefault();
        void work(async () => onAdded(await addBot(token.trim(), label.trim())));
    };

    return (
        <Dialog open onClose={onClose} title={t('bots_add')} description={t('bots_add_about')} preventExternalClose={busy} hideCloseIcon>
            <form id={`${id}-form`} dir={dir} onSubmit={send} ref={mark} className='zbot-dialog zbot:grid zbot:gap-4'>
                <Field label={t('bot_label')} htmlFor={`${id}-label`} hint={t('bot_label_hint')}>
                    <Input id={`${id}-label`} maxLength={60} value={label} onValueChange={setLabel} />
                </Field>
                <Field label={t('token')} htmlFor={`${id}-token`} hint={t('token_kept')}>
                    <Input id={`${id}-token`} type='password' autoComplete='off' dir='ltr' value={token} onValueChange={setToken} />
                </Field>
            </form>
            <Dialog.Footer>
                <Button isSecondary disabled={busy} onClick={onClose}>{t('cancel')}</Button>
                <Button type='submit' form={`${id}-form`} isLoading={busy} disabled={!token.trim()}>{t('check_token')}</Button>
            </Dialog.Footer>
        </Dialog>
    );
}

/** What is said about one of the further bots: its name here, on or off, what it takes over from another, and its end. */
export function ThisBot({ state, bots, onState, onChanged, onGone }: { state: State; bots: BotRow[]; onState: (state: State) => void; onChanged: () => void; onGone: () => void }) {
    const { t } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [label, setLabel] = useState(state.label);
    const [on, setOn] = useState(state.enabled);
    const [from, setFrom] = useState('');
    const [sure, setSure] = useState(false);
    const which = state.which;
    if (which === null) return null;
    const others = bots.filter((bot) => bot.id !== which);

    return (
        <Card title={t('this_bot')} className='zbot-this' actions={<Button size='small' isSecondary onClick={() => setSure(true)}>{t('own_remove')}</Button>}>
            <form
                className='zbot:grid zbot:max-w-xl zbot:gap-4'
                onSubmit={(event) => {
                    event.preventDefault();
                    void work(async () => { await changeBot(which, label.trim(), on); onState({ ...state, label: label.trim(), enabled: on }); onChanged(); }, t('saved'));
                }}
            >
                <Field label={t('bot_label')} htmlFor={`${id}-label`} hint={t('bot_label_hint')}>
                    <Input id={`${id}-label`} maxLength={60} value={label} placeholder={state.bot?.name} onValueChange={setLabel} />
                </Field>
                <Switch controlPosition='end' label={t('bot_enabled')} description={t('bot_enabled_about')} checked={on} onChange={setOn} />
                <div><Button type='submit' isLoading={busy && !sure} disabled={label.trim() === state.label && on === state.enabled}>{t('save')}</Button></div>
            </form>
            <details className='zbot:mt-4'>
                <summary className='zbot:cursor-pointer zbot:py-2 zbot:text-sm zbot-quiet'>{t('copy_title')}</summary>
                <div className='zbot:mt-2 zbot:grid zbot:max-w-xl zbot:gap-3'>
                    <Alert type='info'>{t('copy_about')}</Alert>
                    <div className='zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-2'>
                        <div className='zbot:w-full zbot:max-w-64'>
                            <Select value={from} onChange={(value) => setFrom(String(value))} placeholder={t('choose')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} options={others.map((bot) => ({ value: String(bot.id ?? 'first'), label: called(bot), textLabel: called(bot) }))} />
                        </div>
                        <Button size='small' isLoading={busy && !sure} disabled={!from} onClick={() => void work(async () => { onState(await copyBot(which, from === 'first' ? null : Number(from))); onChanged(); }, t('copied'))}>{t('copy_do')}</Button>
                    </div>
                </div>
            </details>
            {sure && (
                <Sure
                    title={t('bot_remove_ask', { name: state.label || state.bot?.name || '' })}
                    text={t('bot_remove_text')}
                    yes={t('own_remove')}
                    busy={busy}
                    onClose={() => setSure(false)}
                    onYes={() => void work(disconnect).then((gone) => { if (gone) { setSure(false); onGone(); } })}
                />
            )}
        </Card>
    );
}
