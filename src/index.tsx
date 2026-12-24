import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import { useOpen } from './plans';

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('bot', () => import('./Admin'));
        screens.register('link', () => import('./Account'));
        screens.register('messages', () => import('./Server'), { visible: ({ server }) => useOpen('zrzurbot', server) });
    },
});
