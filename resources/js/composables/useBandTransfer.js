import { computed, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';

// Page-side state for TransferToBandDialog. Moving only makes sense with a
// second band to move to, so pages hide the action unless `canTransfer`.
export function useBandTransfer() {
    const page = usePage();
    const canTransfer = computed(() => (page.props.auth?.bands?.length ?? 0) > 1);

    const transferTarget = ref(null); // { type: 'track' | 'media' | 'event', id, name } or { type: 'tracks', ids, name }
    const openTransfer = (type, item) => { transferTarget.value = { type, id: item.id, name: item.name }; };

    return { canTransfer, transferTarget, openTransfer };
}
