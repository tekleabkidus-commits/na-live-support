<script setup lang="ts">
// The profile menu's ways to the other staff pages (Doc 07 FR-03). The server sends only the pages this
// person may open (App\Support\Rbac\WorkspaceLinks); with none there is no list and no heading.
export type PageLink = { key: string; href: string; label: string };

defineProps<{ links: PageLink[]; label: string }>();
</script>

<template>
    <nav
        v-if="links.length > 0"
        :aria-label="label"
        data-testid="page-links"
        class="mb-3 border-b pb-2"
        :style="{ borderColor: 'var(--ds-border-soft)' }"
    >
        <p class="mb-1 text-xs font-semibold" :style="{ color: 'var(--ds-text-label)' }">
            {{ label }}
        </p>
        <a
            v-for="link in links"
            :key="link.key"
            :href="link.href"
            :data-testid="'page-link-' + link.key"
            class="flex min-h-8 items-center rounded-md px-1.5 text-xs hover:underline max-md:min-h-11"
            :style="{ color: 'var(--ds-text-primary)' }"
            >{{ link.label }}</a
        >
    </nav>
</template>
