<script setup lang="ts">
// An email as a mail program shows it (Doc 16 T-02; B7-S14 N02). It stands in a tree of its own, so no
// style of this page reaches it and none of its styles reaches this page. Every link shows where it
// leads and cannot be followed from here (SEC-02).
//
// The page's security policy allows no style written into markup, which is what every email is made
// of. The styles are therefore read under another name and set one by one.
import { onMounted, ref, watch } from 'vue';

const props = defineProps<{ html: string; title: string }>();
const home = ref<HTMLElement | null>(null);

function draw(): void {
    if (!home.value) return;
    const tree = home.value.shadowRoot ?? home.value.attachShadow({ mode: 'open' });
    const parsed = new DOMParser().parseFromString(
        props.html.replaceAll(' style="', ' data-look="'),
        'text/html',
    );
    for (const gone of parsed.querySelectorAll('script,style,link,meta,iframe,form')) gone.remove();
    const styled: [HTMLElement, string][] = [];
    for (const el of [parsed.body, ...parsed.querySelectorAll<HTMLElement>('body *')]) {
        const style = el.getAttribute('data-look');
        if (style !== null) {
            el.removeAttribute('data-look');
            styled.push([el, style]);
        }
        for (const a of [...el.attributes]) if (a.name.startsWith('on')) el.removeAttribute(a.name);
        if (el instanceof HTMLAnchorElement || el.tagName === 'A') {
            el.setAttribute('title', el.getAttribute('href') ?? '');
            el.removeAttribute('href');
        }
    }
    const body = document.createElement('div');
    const outer = styled.find(([el]) => el === parsed.body)?.[1];
    body.append(...[...parsed.body.childNodes].map((node) => document.adoptNode(node)));
    for (const [el, style] of styled) if (el !== parsed.body) el.style.cssText = style;
    if (outer) body.style.cssText = outer;
    tree.replaceChildren(body);
}
onMounted(draw);
watch(() => props.html, draw);
</script>

<template>
    <div ref="home" class="br-mail" role="group" :aria-label="title" data-testid="mail-frame"></div>
</template>
