import { Button, Dialog, httpErrorToHuman, toast } from '@pterodactyl/sdk';
import { type ReactNode, useState } from 'react';
import { useWords } from './words';
import { mark } from './mark';

export type Tone = 'good' | 'wait' | 'bad' | 'none';

const tones: Record<Tone, string> = { good: 'zbot:bg-success', wait: 'zbot:bg-warning', bad: 'zbot:bg-destructive', none: 'zbot:bg-muted-foreground' };

export function Dot({ tone, pulse = false }: { tone: Tone; pulse?: boolean }) {
    return <span aria-hidden className={`zbot-dot zbot:inline-block zbot:size-2 zbot:shrink-0 zbot:rounded-full zbot:transition-colors ${tones[tone]} ${pulse ? 'zbot:motion-safe:animate-pulse' : ''}`} />;
}

/** Runs one thing at a time, says what went wrong, and tells whether it worked. */
export function useWork() {
    const [busy, setBusy] = useState(false);
    const work = async (task: () => Promise<unknown>, good?: string): Promise<boolean> => {
        if (busy) return false;
        setBusy(true);
        try {
            await task();
            if (good) toast.success(good);
            return true;
        } catch (problem) {
            toast.error(httpErrorToHuman(problem));
            return false;
        } finally {
            setBusy(false);
        }
    };
    return { busy, work };
}

export function Sure({ title, text, yes, busy, onYes, onClose }: { title: string; text: string; yes: string; busy: boolean; onYes: () => void; onClose: () => void }) {
    const { t, dir } = useWords();
    return (
        <Dialog open onClose={onClose} title={title} description={text} preventExternalClose={busy} hideCloseIcon>
            <Dialog.Footer>
                <span hidden dir={dir} ref={mark} className='zbot-dialog' />
                <Button isSecondary disabled={busy} onClick={onClose}>{t('cancel')}</Button>
                <Button color='red' isLoading={busy} onClick={onYes}>{yes}</Button>
            </Dialog.Footer>
        </Dialog>
    );
}

export function Problem({ error, busy, onAgain }: { error: unknown; busy: boolean; onAgain: () => void }) {
    const { t } = useWords();
    return (
        <div role='alert' className='zbot-problem zbot:grid zbot:justify-items-start zbot:gap-3 zbot:text-sm'>
            {httpErrorToHuman(error)}
            <Button size='small' isSecondary isLoading={busy} onClick={onAgain}>{t('again')}</Button>
        </div>
    );
}

export function Field({ label, htmlFor, hint, children }: { label: string; htmlFor?: string; hint?: string; children: ReactNode }) {
    return (
        <div className='zbot-field zbot:grid zbot:min-w-0 zbot:gap-1.5'>
            <label htmlFor={htmlFor} className='zbot:text-sm zbot:font-medium'>{label}</label>
            {children}
            {hint && <p className='zbot:text-xs zbot-quiet'>{hint}</p>}
        </div>
    );
}
