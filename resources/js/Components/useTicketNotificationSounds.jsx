import {useEffect,useRef} from 'react';
import {createNotificationSoundPlayer} from '@/Pages/Tasks/notificationSounds.mjs';
import {freshTicketSoundEvents} from './ticketNotificationSounds.mjs';
export default function useTicketNotificationSounds(notifications, identity, feedReady) {
    const player = useRef(null);
    const delivery = useRef({identity:null,ready:false,seen:new Set()});
    useEffect(()=>{
        const audio=createNotificationSoundPlayer(); player.current=audio;
        window.addEventListener('pointerdown',audio.unlock);
        window.addEventListener('keydown',audio.unlock);
        return ()=>{window.removeEventListener('pointerdown',audio.unlock);window.removeEventListener('keydown',audio.unlock);audio.destroy();};
    },[]);
    useEffect(()=>{
        if(delivery.current.identity!==identity) delivery.current={identity,ready:false,seen:new Set()};
        // A recipient/feed reset must re-baseline its first response, not sound old history.
        if(!feedReady){delivery.current.ready=false;delivery.current.seen.clear();return;}
        const state=delivery.current;
        if(!state.ready){notifications.forEach(item=>state.seen.add(item.id));state.ready=true;return;}
        const fresh=freshTicketSoundEvents(notifications,state.seen);
        if(fresh.length) player.current?.play(fresh);
    },[notifications,identity,feedReady]);
}
