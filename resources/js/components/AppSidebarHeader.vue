<script setup lang="ts">
import LanguageSwitch from '@/components/LanguageSwitch.vue';
import ThemeToggle from '@/components/ThemeToggle.vue';
import { Breadcrumb, BreadcrumbItem, BreadcrumbLink, BreadcrumbList, BreadcrumbPage, BreadcrumbSeparator } from '@/components/ui/breadcrumb';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useI18n } from '@/lib/i18n';
import type { BreadcrumbItemType } from '@/types';
import { router } from '@inertiajs/vue3';
import { Search } from 'lucide-vue-next';
import { ref } from 'vue';

defineProps<{
    breadcrumbs?: BreadcrumbItemType[];
}>();

const { t } = useI18n();
const term = ref('');
// one box for every page: jumps to the customer list filtered by name, phone, ID or PPPoE username
const go = () => {
    if (term.value.trim() !== '') router.get(route('customers.index'), { q: term.value.trim() });
};
</script>

<template>
    <header
        class="sticky top-0 z-20 flex h-14 shrink-0 items-center gap-2 border-b bg-card/80 px-4 backdrop-blur supports-[backdrop-filter]:bg-card/70 md:rounded-t-xl md:px-5"
    >
        <div class="flex min-w-0 items-center gap-2">
            <SidebarTrigger class="-ml-1" />
            <template v-if="breadcrumbs && breadcrumbs.length > 0">
                <Breadcrumb>
                    <BreadcrumbList>
                        <template v-for="(item, index) in breadcrumbs" :key="index">
                            <BreadcrumbItem>
                                <template v-if="index === breadcrumbs.length - 1">
                                    <BreadcrumbPage>{{ item.title }}</BreadcrumbPage>
                                </template>
                                <template v-else>
                                    <BreadcrumbLink :href="item.href">
                                        {{ item.title }}
                                    </BreadcrumbLink>
                                </template>
                            </BreadcrumbItem>
                            <BreadcrumbSeparator v-if="index !== breadcrumbs.length - 1" />
                        </template>
                    </BreadcrumbList>
                </Breadcrumb>
            </template>
        </div>
        <form class="relative ml-auto" role="search" @submit.prevent="go">
            <Search class="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
            <input
                v-model="term"
                type="search"
                :placeholder="t('Search customers…')"
                :aria-label="t('Search customers…')"
                class="h-9 w-40 rounded-lg border bg-muted/60 pl-8 pr-3 text-sm outline-none transition focus:w-56 focus:border-ring focus:bg-background focus:ring-2 focus:ring-ring/20 md:w-64 md:focus:w-80"
            />
        </form>
        <ThemeToggle />
        <LanguageSwitch />
    </header>
</template>
