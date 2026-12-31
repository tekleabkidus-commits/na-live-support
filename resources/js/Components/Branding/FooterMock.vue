<script setup lang="ts">
// The foot of an email, always light: that is what the email is (B7-S20 T01).
import type { Facts } from './types';

defineProps<{ look: Facts; address: string; legal: string; color: string }>();
</script>

<template>
    <div class="fm">
        <p v-if="address">{{ address }}</p>
        <p v-if="legal">{{ legal }}</p>
        <p v-if="look.links.length">
            <span v-for="l in look.links" :key="l.url" :title="l.url" :style="{ color }">{{
                l.label
            }}</span>
        </p>
        <p>{{ look.copyright }}</p>
    </div>
</template>

<style scoped>
.fm {
    padding: 14px;
    border: 1px solid #e5e2db;
    border-radius: 9px;
    background: #ffffff;
    color: #4a4842;
    font-size: 11.5px;
    text-align: center;
}
p {
    margin: 0 0 5px;
    white-space: pre-line;
    overflow-wrap: anywhere;
}
span {
    margin: 0 6px;
    text-decoration: underline;
}
</style>
