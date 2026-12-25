import { Button } from '@pterodactyl/sdk';
import { useState } from 'react';
import { type MessageRule, type Named, rulesApi } from './api';
import { Dot, Sure, useWork } from './parts';
import { useWords } from './words';

export default function RuleList({ rules, channels, server, other, onEdit, onChanged, names }: { names?: Record<string, string>; /** Rules of another bot than the one that writes now. */ other?: (rule: MessageRule) => boolean; rules: MessageRule[]; channels: Named[]; server?: string; onEdit: (rule: MessageRule) => void; onChanged: () => void }) {
    const { t } = useWords();
    const { busy, work } = useWork();
    const [away, setAway] = useState<MessageRule | null>(null);
    const [testing, setTesting] = useState<number | null>(null);
    const api = rulesApi(server);
    const where = (rule: MessageRule) => (rule.use_webhook ? t('to_webhook') : `#${channels.find((one) => one.id === rule.channel)?.name ?? t('no_channel')}`);

    return (
        <ul className='zbot:grid'>
            {rules.map((rule) => (
                <li key={rule.id} className='zbot-rule zbot:flex zbot:flex-wrap zbot:items-center zbot:gap-x-4 zbot:gap-y-3 zbot:border-t zbot:border-border zbot:py-3'>
                    <div className='zbot:min-w-0 zbot:flex-[1_1_16rem]'>
                        <p className='zbot:flex zbot:items-baseline zbot:gap-2 zbot:text-sm zbot:font-medium'>
                            <Dot tone={!rule.enabled ? 'none' : rule.problem ? 'bad' : 'good'} />
                            <span className='zbot:min-w-0 zbot:wrap-anywhere'><bdi>{rule.name}</bdi> <bdi className='zbot:font-normal zbot-quiet'>{where(rule)}</bdi></span>
                        </p>
                        <p className='zbot:mt-1 zbot:ps-4 zbot:text-xs zbot-quiet'>
                            {!rule.enabled && `${t('off')}. `}
                            {rule.events.slice(0, 4).map((one) => names?.[one] ?? t(`evn_${one}`)).join(document.documentElement.lang.startsWith('ar') ? '، ' : document.documentElement.lang.startsWith('zh') ? '、' : ', ')}
                            {rule.events.length > 4 && ` +${rule.events.length - 4}`}
                        </p>
                        {other?.(rule) && <p className='zbot:mt-1 zbot:ps-4 zbot:text-xs zbot-quiet'>{t('rule_by_panel')}</p>}
                        {rule.problem && <p className='zbot:mt-1 zbot:ps-4 zbot:text-xs'>{t(`reason_${rule.problem}`)}</p>}
                    </div>
                    <div className='zbot:flex zbot:flex-wrap zbot:gap-2'>
                        <Button size='small' isSecondary isLoading={busy && testing === rule.id} onClick={() => { setTesting(rule.id); void work(async () => { try { await api.test(rule.id); } finally { onChanged(); } }, t('tested')); }}>{t('test')}</Button>
                        <Button size='small' isSecondary onClick={() => onEdit(rule)}>{t('change')}</Button>
                        <Button size='small' isSecondary onClick={() => setAway(rule)}>{t('remove')}</Button>
                    </div>
                </li>
            ))}
            {away && <Sure title={t('rule_remove_ask')} text={t('rule_remove_text')} yes={t('remove')} busy={busy} onClose={() => setAway(null)} onYes={() => void work(async () => { await api.remove(away.id); onChanged(); }).then(() => setAway(null))} />}
        </ul>
    );
}
