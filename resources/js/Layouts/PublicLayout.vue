<script setup>
import { Link } from '@inertiajs/vue3';
import Breadcrumbs from '@/Components/Breadcrumbs.vue';

defineProps({
    // Parents within the shared scope (profile → event → track), [{ label, href }].
    breadcrumbs: { type: Array, default: () => [] },
    // The page brings its own full-width sections instead of the centred column.
    bare: { type: Boolean, default: false },
});
</script>

<template>
    <div class="public-shell">
        <header class="public-nav">
            <Link href="/" class="brand">
                <img class="brand-logo" src="/images/logo.png" alt="Band Bootlegs" />
            </Link>
            <slot name="actions" />
        </header>

        <slot v-if="bare" />
        <template v-else>
            <!-- Below the logo rather than beside it, so a phone has room for a long title. -->
            <div v-if="$slots.header" class="public-header">
                <div class="container">
                    <Breadcrumbs :items="breadcrumbs" class="public-crumbs" />
                    <slot name="header" />
                </div>
            </div>
            <main class="page-main">
                <div class="container">
                    <Breadcrumbs v-if="!$slots.header" :items="breadcrumbs" class="public-crumbs" />
                    <slot />
                </div>
            </main>
        </template>
    </div>
</template>

<style scoped>
.public-shell { min-height: 100vh; min-height: 100dvh; display: flex; flex-direction: column; box-sizing: border-box; padding-bottom: var(--player-height, 0px); }
.public-nav {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    min-height: 68px;
    box-sizing: border-box;
    padding: 12px 32px;
    background: var(--p-surface-0);
}
.brand { display: flex; align-items: center; }
.brand-logo { height: 32px; width: auto; display: block; }
:global(.dark) .brand-logo { content: url('/images/logo-dark.png'); }
.public-header { background: var(--p-surface-0); border-bottom: 1px solid var(--p-surface-200); padding: 0.5rem 0 1.25rem; }
.page-main { flex: 1; padding: 2rem 0; }
.public-crumbs { margin-bottom: 0.5rem; }
.container { max-width: 80rem; margin: 0 auto; padding: 0 32px; }
@media (max-width: 640px) {
    .public-nav { min-height: 56px; padding: 6px 4px 6px 16px; }
    .brand-logo { height: 26px; }
    .page-main { padding: 1.25rem 0; }
    .container { padding: 0 1rem; }
}
</style>
