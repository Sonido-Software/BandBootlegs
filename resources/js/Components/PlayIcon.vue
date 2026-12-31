<script setup>
// Solid play and pause; PrimeIcons only has thin outlines, which disappear at row size.
defineProps({ playing: { type: Boolean, default: false } });
</script>

<template>
    <svg viewBox="0 0 24 24" width="1.2em" height="1.2em" fill="currentColor" aria-hidden="true">
        <path :d="playing ? 'M7 5h3.5v14H7zM13.5 5H17v14h-3.5z' : 'M7 4.5v15l12-7.5z'" />
    </svg>
</template>
