import { http } from '@pterodactyl/sdk';

export interface State {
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
    command_rules: Record<string, CommandRule>;
    look: { name: string; colour: string };
    owners: { on: boolean; channels: string[] };
    own_bots: { on: boolean; most: number; count: number; limit: number };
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
    roles: Named[];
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
const own = '/api/client/extensions/zrzurbot';
const data = async <T>(answer: Promise<{ data: T }>): Promise<T> => (await answer).data;

export const getState = () => data<State>(http.get(`${admin}/state`));
export const saveBot = (token: string, api: string | null) => data<State>(http.post(`${admin}/bot`, { token, api }));
export const saveServer = (server: string) => data<State>(http.post(`${admin}/server`, { server }));
export const found = () => data<Named[]>(http.get(`${admin}/found`));
export const hello = (channel: string | null) => data<State>(http.post(`${admin}/hello`, { channel }));
export const getPortal = (api: string) => data<{ app: string | null }>(http.post(`${admin}/portal`, { api }));
export const saveSecret = (secret: string) => data<State>(http.post(`${admin}/secret`, { secret }));
export const check = () => data<State>(http.post(`${admin}/check`));
export const register = () => data<State>(http.post(`${admin}/commands`));
export const disconnect = () => http.delete(`${admin}/bot`);
export const saveLimits = (limits: Limits) => data<State>(http.put(`${admin}/limits`, limits));
export const getPlaces = () => data<Places>(http.get(`${admin}/places`));
export const findServers = (q: string) => data<Named[]>(http.get(`${admin}/servers`, { params: { q } }));
export const getLinks = (page: number) => data<{ pages: number; total: number; links: Person[] }>(http.get(`${admin}/links`, { params: { page } }));
export const cutLink = (id: number) => http.delete(`${admin}/links/${id}`);

export const getMine = () => data<Mine>(http.get(`${own}/`));
export const look = (code: string) => data<Named>(http.post(`${own}/look`, { code }));
export const agree = (code: string, number: string) => data<Mine>(http.post(`${own}/link`, { code, number }));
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
export interface LookData {
    name: string;
    colour: string;
    language: string;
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
export const openOwners = (channels: string[]) => data<State>(http.put(`${admin}/owners`, { channels }));

/** Cards in channels: of the panel's bot, or of the bot of one server. */
export const postsApi = (server?: string) => {
    const base = server ? `${ofServer(server)}/own` : admin;
    return {
        places: () => data<Places>(http.get(`${base}/places`)),
        list: () => data<Post[]>(http.get(`${base}/posts`)),
        add: (game: string, channel: string, what: What) => data<Post[]>(http.post(`${base}/posts`, { ...(server ? {} : { server: game }), channel, ...what })),
        change: (id: number, what: What) => data<Post[]>(http.put(`${base}/posts/${id}`, what)),
        again: (id: number) => data<Post[]>(http.post(`${base}/posts/${id}/again`)),
        remove: (id: number) => http.delete(`${base}/posts/${id}`),
    };
};

export const saveCommands = (rules: Record<string, CommandRule>) => data<State>(http.put(`${admin}/commandrules`, { rules }));
export const saveLook = (look: LookData) => data<State>(http.put(`${admin}/look`, look));
export const getChoices = () => data<Choices>(http.get(`${admin}/choices`));
export const getRules = () => data<MessageRule[]>(http.get(`${admin}/rules`));
export const getLog = (page: number, only: string) => data<{ pages: number; total: number; entries: LogEntry[] }>(http.get(`${admin}/log`, { params: { page, only } }));
export const retryLog = (id: number) => http.post(`${admin}/log/${id}/again`);
export const clearLog = () => http.delete(`${admin}/log`);

/** The same calls for the administrators and for the people of one server. */
export const rulesApi = (server?: string) => {
    const base = server ? `/api/client/servers/${server}/extensions/zrzurbot/messages` : `${admin}/rules`;
    return {
        create: (body: RuleBody) => http.post(base, body),
        update: (id: number, body: RuleBody) => http.put(`${base}/${id}`, body),
        remove: (id: number) => http.delete(`${base}/${id}`),
        test: (id: number) => http.post(`${base}/${id}/test`),
        preview: (body: { event: string; text: string; mention: string }) => data<Preview>(http.post(server ? `${base}/preview` : `${admin}/preview`, body)),
    };
};
export const getOwner = (server: string) => data<OwnerData>(http.get(`/api/client/servers/${server}/extensions/zrzurbot/messages`));
