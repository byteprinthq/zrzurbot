import { http } from '@pterodactyl/sdk';

export interface State {
    /** Its number among the further bots; null for the first. */
    which: number | null;
    label: string;
    enabled: boolean;
    /** Everybody is answered in the language of the bot. */
    fixed: boolean;
    api: string;
    own: boolean;
    bot: { id: string; name: string } | null;
    invite: string | null;
    server: { id: string; name: string } | null;
    app: string | null;
    secret: boolean;
    listening: boolean;
    public: boolean;
    avatar: string | null;
    address: string;
    reachable: boolean;
    ping: string | null;
    contact: string | null;
    other_bot: boolean;
    commands: boolean;
    limits: Limits;
    language: string;
    command_rules: Record<string, PanelRule>;
    /** Names of the people in the rules, by their id in Zrzur. */
    command_people: Record<string, string>;
    look: { name: string; colour: string; foot: string };
    owners: { on: boolean; channels: string[] };
    own_bots: { on: boolean; most: number; count: number; limit: number };
    /** The role for people with a running server from Shop; null without Shop. */
    buyers: { role: string; problem: string } | null;
    /** Whether the extension Bot Studio is there. */
    studio: boolean;
}

export interface Limits {
    channels: string[];
    roles: string[];
    actions: string[];
    address: boolean;
}

export interface Named {
    id: string;
    name: string;
}

export interface Places {
    channels: Named[];
    /** givable: a button may give it. */
    roles: (Named & { givable: boolean })[];
}

export interface What {
    card: boolean;
    address: boolean;
    every: number;
    alerts: string[];
}

export interface Post extends What {
    id: number;
    server: Named;
    channel: string;
    state: string | null;
    problem: string | null;
    shown: string | null;
}

export interface Person {
    id: number;
    user: string | null;
    name: string;
    zrzur: string;
    since: string;
    used: string | null;
}

export interface Mine {
    bot: { name: string; server: string } | null;
    left: boolean;
    link: { by: 'bot' | 'signin'; name: string; id: string; since: string | null; used: string | null } | null;
}

const admin = '/api/admin/extensions/zrzurbot';
/** The bot the administrator looks at: null is the first, which needs no name. */
let which: number | null = null;
export const lookAt = (bot: number | null) => { which = bot; };
/** An address about that one bot. */
const one = (path: string) => `${admin}${path}${which === null ? '' : `?bot=${which}`}`;
const own = '/api/client/extensions/zrzurbot';
const data = async <T>(answer: Promise<{ data: T }>): Promise<T> => (await answer).data;

export interface BotRow {
    id: number | null;
    label: string;
    name: string;
    avatar: string | null;
    server: string;
    language: string;
    fixed: boolean;
    enabled: boolean;
    state: 'online' | 'silent' | 'off' | 'token' | 'unfinished' | 'other';
}
export interface BotList {
    most: number;
    bots: BotRow[];
}
export const getBots = () => data<BotList>(http.get(`${admin}/bots`));
export const addBot = (token: string, label: string) => data<State>(http.post(`${admin}/bots`, { token, label }));
export const changeBot = (bot: number, label: string, enabled: boolean) => data<BotList>(http.put(`${admin}/bots/${bot}`, { label, enabled }));
export const copyBot = (bot: number, from: number | null) => data<State>(http.post(`${admin}/bots/${bot}/copy`, { from }));
export const getState = () => data<State>(http.get(one(`/state`)));
export const saveBot = (token: string, api: string | null) => data<State>(http.post(one(`/bot`), { token, api }));
export const saveServer = (server: string) => data<State>(http.post(one(`/server`), { server }));
export const found = () => data<Named[]>(http.get(one(`/found`)));
export const hello = (channel: string | null) => data<State>(http.post(one(`/hello`), { channel }));
export const getPortal = (api: string) => data<{ app: string | null }>(http.post(`${admin}/portal`, { api }));
export const saveSecret = (secret: string) => data<State>(http.post(`${admin}/secret`, { secret }));
export const check = () => data<State>(http.post(one(`/check`)));
export const register = () => data<State>(http.post(one(`/commands`)));
export const disconnect = () => http.delete(one(`/bot`));
export const saveLimits = (limits: Limits) => data<State>(http.put(one(`/limits`), limits));
export const getPlaces = () => data<Places>(http.get(one(`/places`)));
export const findServers = (q: string) => data<Named[]>(http.get(one(`/servers`), { params: { q } }));
export const findLinks = (search: string) => data<{ links: Person[] }>(http.get(`${admin}/links`, { params: { search } })).then((found) => found.links);
export const getLinks = (page: number) => data<{ pages: number; total: number; links: Person[] }>(http.get(`${admin}/links`, { params: { page } }));
export const cutLink = (id: number) => http.delete(`${admin}/links/${id}`);

export const getMine = () => data<Mine>(http.get(`${own}/`));
/** known: they sign in here with this very account of Zrzur. signin: what that sign-in is called, when there is one they do not use yet. */
export const look = (code: string) => data<Named & { known: boolean; signin: string | null }>(http.post(`${own}/look`, { code }));
export const agree = (code: string, number: string | null) => data<Mine>(http.post(`${own}/link`, { code, number }));
export interface Notify {
    open: string | null;
    why_no_open: 'dms' | 'public' | null;
    connected: boolean;
    chosen: boolean;
    closed: boolean;
    offer: { id: string; name: string; avatar: string | null } | null;
    groups: { group: string; kinds: { id: string; name: string; zrzur: boolean; mail: boolean; has_mail: boolean }[] }[];
}
export const startConnect = () => data<{ url: string }>(http.post(`${own}/start`));
export const startYes = (id: string) => data<Notify>(http.post(`${own}/start/yes`, { id }));
export const startNo = () => data<Notify>(http.post(`${own}/start/no`));
export const sendTest = () => data<Notify>(http.post(`${own}/test`));
export const getNotify = () => data<Notify>(http.get(`${own}/notify`));
export const saveNotify = (choices: Record<string, { zrzur: boolean; mail: boolean }>) => data<Notify>(http.put(`${own}/notify`, { choices }));
export const back = () => data<Mine>(http.put(`${own}/link`));
export const unlink = () => http.delete(`${own}/link`);

/** Set up once the bot is known, in a server, and its commands are there. Its own connection then carries commands and buttons. */
export const isDone = (state: State): boolean => !!state.bot && !!state.server && state.commands;

export interface CommandRule {
    on: boolean;
    roles: string[];
    channels: string[];
}
/** The panel's bots have more to say about a command than the bot of one server. */
export interface PanelRule extends CommandRule {
    people: string[];
    closed: string[];
    private: boolean;
    wait: number;
    share: boolean;
    name: string;
    about: string;
}
export interface Access {
    names: Record<string, string>;
    rows: { channel: string | null; no: Record<string, 'off' | 'not_private' | 'not_here' | 'not_your_role' | 'only_admin' | 'only_team' | null> }[];
}
export const getAccess = (rules: Record<string, PanelRule>, as: string[], person: number | null) => data<Access>(http.post(one('/access'), { rules, as, person }));
/** One thing the bot says: as it came, and in the administrator's own words. */
export interface Said {
    name: string;
    original: string;
    own: string | null;
    /** What the bot puts in by itself. */
    parts: string[];
    /** One short line, as on a button. */
    short: boolean;
    most: number;
}

export interface TextList {
    language: string;
    counts: Record<string, number>;
    groups: Record<string, Said[]>;
    samples: Record<string, string>;
    bot: string;
    avatar: string | null;
    /** Whether the person reading this has connected their own account, so that a test can reach them. */
    me: boolean;
}

export interface LookData {
    name: string;
    colour: string;
    foot: string;
    language: string;
    fixed: boolean;
    owners: boolean;
    channels: string[];
}
export interface Scope {
    servers: Named[];
    eggs: number[];
    nodes: number[];
}
export interface MessageRule {
    id: number;
    name: string;
    enabled: boolean;
    events: string[];
    channel: string | null;
    use_webhook: boolean;
    mention: string;
    quiet_from: string | null;
    quiet_to: string | null;
    timezone: string;
    bundle: boolean;
    text: string | null;
    scope: Scope;
    problem: string | null;
}
export interface Choices {
    groups: Record<string, string[]>;
    names?: Record<string, string>;
    sets: Record<string, string[]>;
    eggs: { id: number; name: string }[];
    nodes: { id: number; name: string }[];
}
export interface LogEntry {
    title?: string | null;
    id: number;
    kind: 'message' | 'person' | 'command';
    event: string;
    who: string | null;
    rule: string | null;
    server: string | null;
    subject: string | null;
    state: 'waiting' | 'sent' | 'failed';
    reason: string | null;
    why: string | null;
    tries: number;
    at: string | null;
    due: string | null;
}
export interface OwnerData {
    /** Its own bot writes the messages. */
    own: boolean;
    panel_channels: Named[];
    /** An administrator may switch the messages of the panel's bot on from here. */
    switch: boolean;
    channels_open: string[];
    may_bot: boolean;
    own_open: boolean;
    limit: number;
    ready: boolean;
    linked: boolean;
    channels: Named[];
    groups: Record<string, string[]>;
    rules: (MessageRule & { own: boolean })[];
}
/** The bot a server has of its own. Its token is never in here. */
export interface OwnBot {
    open: boolean;
    full: boolean;
    portal: string | null;
    bot: { id: string; name: string; avatar: string | null } | null;
    invite: string;
    chat: Named | null;
    listening: boolean;
    state: 'fine' | 'token' | 'silent' | 'suspended' | 'closed' | 'other';
    language: string;
    channels: string[];
    roles: string[];
    rules: Record<string, CommandRule>;
}
export type RuleBody = Omit<MessageRule, 'id' | 'problem' | 'scope' | 'use_webhook'> & {
    use_webhook: boolean;
    webhook: string;
    scope: { servers: string[]; eggs: number[]; nodes: number[] };
};
export interface Preview {
    content: string;
    name: string;
}

const ofServer = (server: string) => `/api/client/servers/${server}/extensions/zrzurbot`;
export const getOwn = (server: string) => data<OwnBot>(http.get(`${ofServer(server)}/own`));
export const saveOwnToken = (server: string, token: string) => data<OwnBot>(http.post(`${ofServer(server)}/own/token`, { token }));
export const ownFound = (server: string) => data<Named[]>(http.get(`${ofServer(server)}/own/found`));
export const saveOwnChat = (server: string, chat: string) => data<OwnBot>(http.post(`${ofServer(server)}/own/chat`, { server: chat }));
export const saveOwnLimits = (server: string, now: Pick<OwnBot, 'channels' | 'roles' | 'language' | 'rules'>) => data<OwnBot>(http.put(`${ofServer(server)}/own/limits`, now));
export const checkOwn = (server: string) => data<OwnBot>(http.post(`${ofServer(server)}/own/check`));
export const removeOwn = (server: string) => http.delete(`${ofServer(server)}/own`);
export const saveOwnBots = (on: boolean, most: number) => data<State>(http.put(`${admin}/own`, { on, most }));
export const saveBuyers = (role: string) => data<State>(http.put(`${admin}/buyers`, { role }));
export const openOwners = (channels: string[]) => data<State>(http.put(`${admin}/owners`, { channels }));

/** Cards in channels: of the panel's bot, or of the bot of one server. */
export const postsApi = (server?: string) => {
    const at = (path: string) => (server ? `${ofServer(server)}/own${path}` : one(path));
    return {
        places: () => data<Places>(http.get(at(`/places`))),
        list: () => data<Post[]>(http.get(at(`/posts`))),
        add: (game: string, channel: string, what: What) => data<Post[]>(http.post(at(`/posts`), { ...(server ? {} : { server: game }), channel, ...what })),
        change: (id: number, what: What) => data<Post[]>(http.put(at(`/posts/${id}`), what)),
        again: (id: number) => data<Post[]>(http.post(at(`/posts/${id}/again`))),
        remove: (id: number) => http.delete(at(`/posts/${id}`)),
    };
};

export const saveCommands = (rules: Record<string, PanelRule>) => data<State>(http.put(one(`/commandrules`), { rules }));
export const saveLook = (look: LookData) => data<State>(http.put(one(`/look`), look));
export const getTexts = (language: string) => data<TextList>(http.get(one(`/texts`), { params: { language } }));
export const saveText = (language: string, name: string, text: string) => data<TextList>(http.put(one(`/texts`), { language, name, text }));
export const clearTexts = (language: string, all: boolean) => data<TextList>(http.delete(one(`/texts`), { data: { language, all } }));
export const testText = (language: string, name: string, text: string) => http.post(one(`/texts/test`), { language, name, text });
export const getChoices = () => data<Choices>(http.get(one(`/choices`)));
export const getRules = () => data<MessageRule[]>(http.get(one(`/rules`)));
export interface HomeData {
    /** products: null without Shop. */
    begin: { post: boolean; people: boolean; products: boolean | null; text: string };
    shop: { today: string; month: string; orders: number; ending: number; requests: number; products: number; open: boolean } | null;
    problems: { kind: 'note' | 'post' | 'failed' | 'buyers'; name: string }[];
    last: LogEntry[];
}
export const getHome = () => data<HomeData>(http.get(one('/home')));
export const getLog = (page: number, only: string) => data<{ pages: number; total: number; entries: LogEntry[] }>(http.get(one(`/log`), { params: { page, only } }));
export const retryLog = (id: number) => http.post(one(`/log/${id}/again`));
export const clearLog = () => http.delete(one(`/log`));

/** The same calls for the administrators and for the people of one server. */
export const rulesApi = (server?: string) => {
    const base = server ? `/api/client/servers/${server}/extensions/zrzurbot/messages` : '/rules';
    const at = (path = '') => (server ? `${base}${path}` : one(`${base}${path}`));
    return {
        create: (body: RuleBody) => http.post(at(), body),
        update: (id: number, body: RuleBody) => http.put(at(`/${id}`), body),
        remove: (id: number) => http.delete(at(`/${id}`)),
        test: (id: number) => http.post(at(`/${id}/test`)),
        preview: (body: { event: string; text: string; mention: string }) => data<Preview>(http.post(server ? at('/preview') : one('/preview'), body)),
    };
};
export const getOwner = (server: string) => data<OwnerData>(http.get(`/api/client/servers/${server}/extensions/zrzurbot/messages`));

/** One button under a message; name is the game server's, for showing it. */
export interface NoteButton {
    kind: 'servers' | 'server' | 'link' | 'status' | 'tickets' | 'help' | 'shop' | 'wallet' | 'orders' | 'product' | 'role' | 'text' | 'url';
    label: string;
    style: 'Primary' | 'Secondary' | 'Success' | 'Danger';
    value: string;
    name?: string | null;
}
export interface NoteBody {
    channel: string;
    title: string;
    text: string;
    colour: string;
    image: string;
    roles: string[];
    buttons: NoteButton[];
    /** Only for the answer of a command; empty: it stands in a channel. */
    command: string;
    about: string;
    public: boolean;
    channels: string[];
}
export interface Note extends NoteBody {
    id: number;
    shown: boolean;
    problem: 'gone' | 'forbidden' | 'other' | null;
}
export interface NoteList {
    most: number;
    buttons: number;
    colour: string;
    name: string;
    avatar: string | null;
    /** What a button can do on this panel, with the name it has when it is given none. */
    kinds: Partial<Record<NoteButton['kind'], string>>;
    notes: Note[];
    /** Of the extension Shop, when it is there. */
    products: Named[];
    most_commands: number;
    commands: Note[];
}
export const getNotes = () => data<NoteList>(http.get(one('/notes')));
export const saveNote = (id: number | null, body: NoteBody) => data<NoteList>(id === null ? http.post(one('/notes'), body) : http.put(one(`/notes/${id}`), body));
export const showNote = (id: number) => data<NoteList>(http.post(one(`/notes/${id}/again`)));
export const removeNote = (id: number) => data<NoteList>(http.delete(one(`/notes/${id}`)));
