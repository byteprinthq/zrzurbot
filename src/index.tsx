import './styles.css';
import { definePterodactylExtension, http } from '@pterodactyl/sdk';
import { useSuspenseQuery } from '@tanstack/react-query';
import { useOpen, useSaid } from './plans';
import { named } from './named';

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('bot', named(() => import('./Admin')));
        screens.register('link', named(() => import('./Account')));
        screens.register('messages', named(() => import('./Server')), {
            // Not in the menu when there is nothing on it for this person: no bot of the panel for this server, and none of its own allowed.
            visible: function useBotPage({ server }) {
                const open = useOpen('zrzurbot', server);
                const uuid = server?.attributes.uuid ?? '';
                const said = useSaid<{ show: boolean }>('zrzurbot', uuid);
                const asks = !!uuid && open && !said;
                const { data } = useSuspenseQuery({
                    queryKey: ['zbot', 'here', uuid, asks],
                    queryFn: async (): Promise<{ show: boolean; unknown?: boolean }> => {
                        try {
                            return (await http.get<{ show: boolean }>(`/api/client/servers/${uuid}/extensions/zrzurbot/here`)).data;
                        } catch {
                            // Unknown is not "no": it is asked again soon.
                            return { show: false, unknown: true };
                        }
                    },
                    initialData: asks ? undefined : { show: false },
                    staleTime: ({ state }) => (!asks ? Infinity : state.data?.unknown ? 5000 : 60_000),
                    retry: false,
                });
                return open && (said ?? data).show;
            },
        });
    },
});
