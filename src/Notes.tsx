import { Button, Card, Dialog, Input, Select, Spinner, Switch, TextArea } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useId, useState } from 'react';
import { findServers, getNotes, getPlaces, type Named, type Note, type NoteBody, type NoteButton, type NoteList, type Places, removeNote, saveNote, showNote } from './api';
import { options } from './Limits';
import { Dot, Field, Problem, Sure, useWork } from './parts';
import { Markdown } from './RuleEditor';
import { useWords } from './words';
import { mark } from './mark';

const styles = ['Primary', 'Secondary', 'Success', 'Danger'] as const;
const empty: NoteBody = { channel: '', title: '', text: '', colour: '', image: '', roles: [], buttons: [], command: '', about: '', public: false, channels: [] };

/** What the administrator writes into channels, with buttons of its own. */
export default function Notes() {
    const { t } = useWords();
    const client = useQueryClient();
    const { busy, work } = useWork();
    const [open, setOpen] = useState<Note | 'new' | null>(null);
    const [away, setAway] = useState<Note | null>(null);
    const [again, setAgain] = useState<number | null>(null);
    const list = useQuery({ queryKey: ['zbot', 'notes'], queryFn: getNotes, refetchInterval: 60_000 });
    const places = useQuery({ queryKey: ['zbot', 'places'], queryFn: getPlaces, staleTime: 30_000 });
    const set = (next: NoteList) => client.setQueryData(['zbot', 'notes'], next);
    const channel = (id: string) => {
        const found = places.data?.channels.find((one) => one.id === id);
        return found ? `#${found.name}` : places.data ? t('no_channel') : '';
    };

    return (
        <Card title={t('notes_title')} className='zbot-notes' actions={<Button size='small' disabled={!list.data || !places.data || list.data.notes.length >= list.data.most} onClick={() => setOpen('new')}>{t('note_new')}</Button>}>
            <p className='zbot:mb-4 zbot:max-w-2xl zbot:text-sm zbot:text-pretty zbot-quiet'>{t('notes_about')}</p>
            {list.error && !list.data ? (
                <Problem error={list.error} busy={list.isFetching} onAgain={() => void list.refetch()} />
            ) : !list.data ? (
                <Spinner centered />
            ) : list.data.notes.length === 0 ? (
                <p className='zbot:text-sm'>{t('notes_none')}</p>
            ) : (
                <ul className='zbot:grid'>
                    {list.data.notes.map((note) => (
                        <li key={note.id} className='zbot-note zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-x-4 zbot:gap-y-3 zbot:border-t zbot:border-border zbot:py-3 zbot:last:pb-0'>
                            <div className='zbot:min-w-0 zbot:flex-[1_1_16rem]'>
                                <p className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-sm zbot:font-medium'>
                                    <Dot tone={note.problem ? 'bad' : note.shown ? 'good' : 'none'} />
                                    <span className='zbot:min-w-0 zbot:wrap-anywhere'>
                                        <bdi>{note.title || note.text.split('\n')[0].slice(0, 80) || t('note_image')}</bdi>{'  '}
                                        <bdi className='zbot:font-normal zbot-quiet'>{channel(note.channel)}</bdi>
                                    </span>
                                </p>
                                <p className='zbot:mt-1 zbot:ps-4 zbot:text-xs zbot:wrap-anywhere zbot-quiet'>
                                    {note.problem ? t(note.problem === 'gone' ? 'problem_gone' : note.problem === 'forbidden' ? 'problem_forbidden' : 'problem_other') : note.shown ? note.buttons.map((one) => one.label || list.data.kinds[one.kind] || t(`kind_${one.kind}`)).join(', ') : t('note_hidden')}
                                </p>
                            </div>
                            <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                                {note.problem && <Button size='small' isLoading={busy && again === note.id} onClick={() => { setAgain(note.id); void work(async () => set(await showNote(note.id))); }}>{t('post_again')}</Button>}
                                <Button size='small' isSecondary disabled={!places.data} onClick={() => setOpen(note)}>{t('change')}</Button>
                                <Button size='small' isSecondary onClick={() => setAway(note)}>{t('remove')}</Button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {open && list.data && places.data && <Editor note={open === 'new' ? null : open} list={list.data} channels={places.data.channels} roles={places.data.roles} onSaved={set} onClose={() => setOpen(null)} />}
            {away && (
                <Sure
                    title={t('note_remove_ask')}
                    text={t('note_remove_text')}
                    yes={t('remove')}
                    busy={busy}
                    onClose={() => setAway(null)}
                    onYes={() => void work(async () => set(await removeNote(away.id))).then((done) => { if (done) setAway(null); })}
                />
            )}
        </Card>
    );
}

/** Commands of the administrator's own: a name, an answer, and buttons under it. */
export function OwnCommands() {
    const { t } = useWords();
    const client = useQueryClient();
    const { busy, work } = useWork();
    const [open, setOpen] = useState<Note | 'new' | null>(null);
    const [away, setAway] = useState<Note | null>(null);
    const list = useQuery({ queryKey: ['zbot', 'notes'], queryFn: getNotes, refetchInterval: 60_000 });
    const places = useQuery({ queryKey: ['zbot', 'places'], queryFn: getPlaces, staleTime: 30_000 });
    const set = (next: NoteList) => { client.setQueryData(['zbot', 'notes'], next); void client.invalidateQueries({ queryKey: ['zbot', 'access'] }); };

    return (
        <Card title={t('own_commands')} className='zbot-own-commands' actions={<Button size='small' disabled={!list.data || !places.data || list.data.commands.length >= list.data.most_commands} onClick={() => setOpen('new')}>{t('own_command_new')}</Button>}>
            <p className='zbot:mb-4 zbot:max-w-2xl zbot:text-sm zbot:text-pretty zbot-quiet'>{t('own_commands_about')}</p>
            {list.error && !list.data ? (
                <Problem error={list.error} busy={list.isFetching} onAgain={() => void list.refetch()} />
            ) : !list.data ? (
                <Spinner centered />
            ) : list.data.commands.length === 0 ? (
                <p className='zbot:text-sm'>{t('own_commands_none')}</p>
            ) : (
                <ul className='zbot:grid'>
                    {list.data.commands.map((note) => (
                        <li key={note.id} className='zbot-note zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-x-4 zbot:gap-y-3 zbot:border-t zbot:border-border zbot:py-3 zbot:last:pb-0'>
                            <div className='zbot:min-w-0 zbot:flex-[1_1_16rem]'>
                                <p className='zbot:text-sm zbot:font-medium zbot:wrap-anywhere'><bdi>/{note.command}</bdi></p>
                                <p className='zbot:mt-1 zbot:text-xs zbot:wrap-anywhere zbot-quiet'><bdi>{note.about || note.title || note.text.slice(0, 100)}</bdi></p>
                            </div>
                            <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                                <Button size='small' isSecondary disabled={!places.data} onClick={() => setOpen(note)}>{t('change')}</Button>
                                <Button size='small' isSecondary onClick={() => setAway(note)}>{t('remove')}</Button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {open && list.data && places.data && <Editor command note={open === 'new' ? null : open} list={list.data} channels={places.data.channels} roles={places.data.roles} onSaved={set} onClose={() => setOpen(null)} />}
            {away && <Sure title={t('own_command_remove')} text={t('own_command_remove_text', { name: `/${away.command}` })} yes={t('remove')} busy={busy} onClose={() => setAway(null)} onYes={() => void work(async () => set(await removeNote(away.id))).then((done) => { if (done) setAway(null); })} />}
        </Card>
    );
}

function Editor({ command = false, note, list, channels, roles, onSaved, onClose }: { command?: boolean; note: Note | null; list: NoteList; channels: Named[]; roles: Places['roles']; onSaved: (next: NoteList) => void; onClose: () => void }) {
    const { t, dir } = useWords();
    const id = useId();
    const { busy, work } = useWork();
    const [now, setNow] = useState<NoteBody>(() => (note ? { channel: note.channel, title: note.title, text: note.text, colour: note.colour, image: note.image, roles: note.roles, buttons: note.buttons, command: note.command, about: note.about, public: note.public, channels: note.channels } : empty));
    const set = (part: Partial<NoteBody>) => setNow({ ...now, ...part });
    // One button at a time is open; the others are a line each.
    const [opened, setOpened] = useState<number | null>(null);
    const button = (at: number, part: Partial<NoteButton>) => set({ buttons: now.buttons.map((one, place) => (place === at ? { ...one, ...part } : one)) });
    const kinds = Object.keys(list.kinds) as NoteButton['kind'][];
    const ready = !!(command ? now.command.trim() : now.channel) && !!(now.title.trim() || now.text.trim() || now.image.trim()) && now.buttons.every((one) => !['server', 'text', 'url', 'role', 'product'].includes(one.kind) || one.value.trim() !== '');

    return (
        <Dialog open onClose={onClose} title={t(command ? (note ? 'own_command_change' : 'own_command_new') : note ? 'note_change' : 'note_new')} preventExternalClose={busy} hideCloseIcon>
            <div dir={dir} ref={mark} className='zbot-dialog zbot-editor'>
                <div className='zbot:grid zbot:content-start zbot:gap-5'>
                {command && (
                    <>
                        <Field label={t('own_command_name')} htmlFor={`${id}-command`} hint={t('cmd_name_hint')}>
                            <Input id={`${id}-command`} maxLength={32} value={now.command} placeholder='rules' onChange={(event) => set({ command: event.target.value.toLowerCase().replace(/^\//, '').replace(/\s+/g, '-') })} />
                        </Field>
                        <Field label={t('cmd_words')} htmlFor={`${id}-about`}>
                            <Input id={`${id}-about`} maxLength={100} value={now.about} onChange={(event) => set({ about: event.target.value })} />
                        </Field>
                        <Switch controlPosition='end' label={t('own_command_public')} description={t('own_command_public_hint')} checked={now.public} onChange={(on) => set({ public: on })} />
                    </>
                )}
                {!command && <Field label={t('post_channel')} htmlFor={`${id}-channel`}>
                    <Select id={`${id}-channel`} value={now.channel || undefined} onChange={(value) => set({ channel: String(value) })} options={options(channels, now.channel ? [now.channel] : [], '#')} placeholder={t('choose')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                </Field>}
                <Field label={t('note_title')} htmlFor={`${id}-title`}>
                    <Input id={`${id}-title`} maxLength={200} value={now.title} onChange={(event) => set({ title: event.target.value })} />
                </Field>
                <Field label={t('note_body')} htmlFor={`${id}-text`}>
                    <TextArea id={`${id}-text`} rows={5} maxLength={4000} value={now.text} onChange={(event) => set({ text: event.target.value })} />
                </Field>

                <fieldset className='zbot:grid'>
                    <legend className='zbot:mb-2 zbot:text-sm zbot:font-semibold'>{t('note_buttons')}</legend>
                    {now.buttons.map((one, at) => (
                        // Two buttons may be the same, so only the place tells them apart.
                        <Line key={at} one={one} at={at} kinds={kinds} word={list.kinds[one.kind] ?? ''} roles={roles} products={list.products} onChange={(part) => button(at, part)} open={opened === at} onToggle={() => setOpened(opened === at ? null : at)} onRemove={() => { set({ buttons: now.buttons.filter((_, place) => place !== at) }); setOpened(null); }} onUp={at === 0 ? undefined : () => { const next = [...now.buttons]; [next[at - 1], next[at]] = [next[at], next[at - 1]]; set({ buttons: next }); setOpened(at - 1); }} />
                    ))}
                    {now.buttons.length < list.buttons && <div><Button size='small' isSecondary onClick={() => { setOpened(now.buttons.length); set({ buttons: [...now.buttons, { kind: 'servers', label: '', style: now.buttons.length ? 'Secondary' : 'Primary', value: '' }] }); }}>{t('note_button_add')}</Button></div>}
                </fieldset>

                <details open={!!(now.colour || now.image || now.roles.length || now.channels.length)}>
                    <summary className='zbot:cursor-pointer zbot:py-2 zbot:text-sm zbot-quiet'>{t('note_more')}</summary>
                    <div className='zbot:mt-2 zbot:grid zbot:gap-4'>
                        <label className='zbot:flex zbot:min-h-10 zbot:items-center zbot:gap-3 zbot:text-sm'>
                            <input type='color' className='zbot-colour' value={now.colour || list.colour} onChange={(event) => set({ colour: event.target.value })} />
                            {t('note_style')}
                        </label>
                        <Field label={t('note_image')} htmlFor={`${id}-image`}>
                            <Input id={`${id}-image`} type='url' dir='ltr' maxLength={2000} value={now.image} placeholder='https://' onChange={(event) => set({ image: event.target.value })} />
                        </Field>
                        {command && (
                            <Field label={t('cmd_channels')} htmlFor={`${id}-channels`}>
                                <Select multiple id={`${id}-channels`} value={now.channels} onChange={(chosen) => set({ channels: chosen.map(String) })} options={options(channels, now.channels, '#')} placeholder={t('cmd_any')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                            </Field>
                        )}
                        <Field label={t(command ? 'cmd_roles' : 'note_roles')} htmlFor={`${id}-roles`}>
                            <Select multiple id={`${id}-roles`} value={now.roles} onChange={(chosen) => set({ roles: chosen.map(String) })} options={options(roles, now.roles)} placeholder={t('roles_all')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                        </Field>
                    </div>
                </details>

                </div>
                <Preview body={now} list={list} />
            </div>
            <Dialog.Footer>
                <Button isSecondary disabled={busy} onClick={onClose}>{t('cancel')}</Button>
                <Button isLoading={busy} disabled={!ready} onClick={() => void work(async () => onSaved(await saveNote(note?.id ?? null, now)), t(note || command ? 'saved' : 'note_sent')).then((done) => { if (done) onClose(); })}>{t(note || command ? 'save' : 'note_send')}</Button>
            </Dialog.Footer>
        </Dialog>
    );
}

function Line({ one, at, kinds, word, roles, products, open, onToggle, onChange, onRemove, onUp }: { one: NoteButton; at: number; kinds: NoteButton['kind'][]; word: string; roles: Places['roles']; products: Named[]; open: boolean; onToggle: () => void; onChange: (part: Partial<NoteButton>) => void; onRemove: () => void; onUp: (() => void) | undefined }) {
    const { t } = useWords();
    const id = useId();
    const [search, setSearch] = useState('');
    const servers = useQuery({ queryKey: ['zbot', 'servers', search], queryFn: () => findServers(search), enabled: one.kind === 'server', staleTime: 30_000 });
    const found = servers.data ?? [];
    const chosen = one.value && !found.some((server) => server.id === one.value) ? [{ id: one.value, name: one.name ?? one.value }] : [];

    return (
        <div role='group' aria-label={one.label || word || String(at + 1)} className='zbot-line zbot:border-t zbot:border-border'>
            <button type='button' aria-expanded={open} className='zbot-fold' onClick={onToggle}>
                <span aria-hidden className={`zbot-paint zbot-paint-${one.kind === 'url' ? 'Secondary' : one.style}`} />
                <bdi className='zbot:min-w-0 zbot:truncate zbot:font-medium'>{one.label.trim() || word}</bdi>
                <span className='zbot:ms-auto zbot:shrink-0 zbot:text-xs zbot-quiet'>{t(`kind_${one.kind}`)}</span>
            </button>
            {open && (
                <div className='zbot:grid zbot:gap-3 zbot:pb-3'>
                    <div className='zbot:grid zbot:gap-3 zbot:sm:grid-cols-2'>
                        <Field label={t('note_kind')} htmlFor={`${id}-kind`}>
                            <Select id={`${id}-kind`} value={one.kind} onChange={(kind) => onChange({ kind: kind as NoteButton['kind'], value: '', name: null })} options={kinds.map((kind) => ({ value: kind, label: t(`kind_${kind}`), textLabel: t(`kind_${kind}`) }))} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                        </Field>
                        <Field label={t('note_label')} htmlFor={`${id}-label`}>
                            <Input id={`${id}-label`} maxLength={80} value={one.label} placeholder={word} onChange={(event) => onChange({ label: event.target.value })} />
                        </Field>
                    </div>
                    {one.kind === 'server' && (
                        <Field label={t('post_server')} htmlFor={`${id}-server`}>
                            <Select id={`${id}-server`} value={one.value || undefined} onChange={(value) => onChange({ value: String(value), name: found.find((server) => server.id === value)?.name ?? one.name })} onSearchChange={setSearch} options={[...chosen, ...found].map((server) => ({ value: server.id, label: server.name, textLabel: server.name }))} placeholder={t('choose')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                        </Field>
                    )}
                    {one.kind === 'role' && (
                        <Field label={t('note_give')} htmlFor={`${id}-role`} hint={t('note_give_hint')}>
                            <Select id={`${id}-role`} value={one.value || undefined} onChange={(value) => onChange({ value: String(value) })} options={options(roles.filter((role) => role.givable), one.value ? [one.value] : [])} placeholder={t('choose')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                        </Field>
                    )}
                    {one.kind === 'product' && (
                        <Field label={t('kind_product')} htmlFor={`${id}-product`}>
                            <Select id={`${id}-product`} value={one.value || undefined} onChange={(value) => onChange({ value: String(value) })} options={options(products, one.value ? [one.value] : [])} placeholder={t('choose')} searchPlaceholder={t('search')} />
                        </Field>
                    )}
                    {one.kind === 'text' && (
                        <Field label={t('note_answer')} htmlFor={`${id}-answer`} hint={t('note_answer_hint')}>
                            <TextArea id={`${id}-answer`} rows={3} maxLength={1800} value={one.value} onChange={(event) => onChange({ value: event.target.value })} />
                        </Field>
                    )}
                    {one.kind === 'url' && (
                        <Field label={t('note_address')} htmlFor={`${id}-url`}>
                            <Input id={`${id}-url`} type='url' dir='ltr' maxLength={500} placeholder='https://' value={one.value} onChange={(event) => onChange({ value: event.target.value })} />
                        </Field>
                    )}
                    <div className='zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-2'>
                        {one.kind !== 'url' && styles.map((style) => (
                            <button key={style} type='button' aria-pressed={one.style === style} className='zbot-tab zbot-swatch' onClick={() => onChange({ style })}>
                                <span aria-hidden className={`zbot-paint zbot-paint-${style}`} />
                                {t(`style_${style.toLowerCase()}`)}
                            </button>
                        ))}
                        <span className='zbot:ms-auto zbot:flex zbot:gap-2'>
                            {onUp && <Button size='small' isSecondary onClick={onUp}>{t('move_up')}</Button>}
                            <Button size='small' isSecondary onClick={onRemove}>{t('remove')}</Button>
                        </span>
                    </div>
                </div>
            )}
        </div>
    );
}

/** How it will stand in the channel, drawn from what is typed. */
function Preview({ body, list }: { body: NoteBody; list: NoteList }) {
    const { t } = useWords();
    const image = /^https?:\/\/[^\s/]\S*$/i.test(body.image) ? body.image : '';
    const [broken, setBroken] = useState('');

    return (
        <figure className='zbot-preview' translate='no' aria-label={t('preview')}>
            <figcaption className='zbot:flex zbot:items-center zbot:gap-2 zbot:text-sm zbot:font-semibold'>
                {list.avatar && <img src={list.avatar} alt='' width={24} height={24} className='zbot:size-6 zbot:rounded-md zbot:object-cover' />}
                <bdi>{list.name}</bdi>
            </figcaption>
            <div className='zbot-embed' style={{ borderInlineStartColor: body.colour || list.colour }}>
                {body.title.trim() && <p className='zbot:text-sm zbot:font-semibold zbot:wrap-anywhere'><bdi>{body.title}</bdi></p>}
                {body.text.trim() ? <div className='zbot:text-sm zbot:whitespace-pre-wrap zbot:wrap-anywhere'><Markdown text={body.text} /></div> : !body.title.trim() && !image && <p className='zbot:text-sm zbot-quiet'>…</p>}
                {image && image !== broken && <img src={image} alt='' referrerPolicy='no-referrer' onError={() => setBroken(image)} className='zbot:mt-1 zbot:max-h-56 zbot:max-w-full zbot:rounded-md zbot:object-contain' />}
            </div>
            {[body.buttons.slice(0, 5), body.buttons.slice(5)].filter((row) => row.length > 0).map((row, at) => (
                <div key={at} className='zbot:mt-1 zbot:flex zbot:flex-wrap zbot:gap-2'>
                    {row.map((one, place) => <span key={place} className={`zbot-press zbot-paint-${one.kind === 'url' ? 'Secondary' : one.style}`}><bdi>{one.label.trim() || list.kinds[one.kind]}</bdi></span>)}
                </div>
            ))}
        </figure>
    );
}
