const KEY = 'zbot-code';
const LIFE = 10 * 60_000;

/** The code of the link from the chat. The page behind that link (php/Door.php) puts it here, for this tab only, so that signing in first does not lose it. */
export function readCode(): string | null {
    try {
        const [since, code] = (window.sessionStorage.getItem(KEY) ?? '').split(' ');
        if (code && Date.now() - Number(since) < LIFE) return code;
        dropCode();
    } catch {
        // A browser that keeps nothing cannot sign in to the panel either.
    }
    return null;
}

export const dropCode = () => window.sessionStorage.removeItem(KEY);
