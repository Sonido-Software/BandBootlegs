<script setup>
import { ref, watch } from 'vue';
import Button from 'primevue/button';
import Dialog from 'primevue/dialog';
import InputText from 'primevue/inputtext';
import { useToast } from 'primevue/usetoast';
import { apiFetch } from '@/composables/useS3Upload';

// Renames a song. Open while `target` ({ id, name }) is set.
const target = defineModel('target', { type: Object, default: null });
const emit = defineEmits(['renamed']);

const toast = useToast();
const name = ref('');
const busy = ref(false);

watch(target, (t) => { if (t) name.value = t.name; });

const submit = async () => {
    const value = name.value.trim();
    if (!value || busy.value) return;
    busy.value = true;
    try {
        const res = await apiFetch(route('tracks.update', target.value.id), { method: 'PATCH', body: { original_name: value } });
        if (!res.ok) throw new Error(`rename failed (${res.status})`);
        target.value = null;
        emit('renamed', value);
    } catch (err) {
        toast.add({ severity: 'error', summary: 'Rename failed', detail: err.message, life: 4000 });
    } finally {
        busy.value = false;
    }
};
</script>

<template>
    <Dialog :visible="!!target" modal header="Rename song" :style="{ width: '26rem', maxWidth: '92vw' }" @update:visible="target = null">
        <form id="rename-form" @submit.prevent="submit">
            <label for="rename-name">Song name</label>
            <InputText id="rename-name" v-model="name" autofocus fluid maxlength="255" />
        </form>
        <template #footer>
            <Button label="Cancel" text @click="target = null" />
            <Button type="submit" form="rename-form" label="Save" :loading="busy" :disabled="!name.trim()" />
        </template>
    </Dialog>
</template>

<style scoped>
form { display: flex; flex-direction: column; gap: 0.5rem; }
label { font-size: 0.875rem; font-weight: 500; }
</style>
