// Classic's chips and the admin panel's previews ask for an effect with this event, from the control it plays on.
import { playEffect, type ReactionEffect } from '@/lib/reactions/effects';

document.addEventListener('reaction-effect:play', (event) => {
    const { effect, force } = (event as CustomEvent<{ effect: ReactionEffect; force?: boolean }>).detail;
    if (event.target instanceof Element) {
        playEffect(effect, event.target, force);
    }
});
