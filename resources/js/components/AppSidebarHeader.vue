<script setup lang="ts">
import LanguageSwitch from '@/components/LanguageSwitch.vue';
import { Breadcrumb, BreadcrumbItem, BreadcrumbLink, BreadcrumbList, BreadcrumbPage, BreadcrumbSeparator } from '@/components/ui/breadcrumb';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useI18n } from '@/lib/i18n';
import type { BreadcrumbItemType } from '@/types';
import { router } from '@inertiajs/vue3';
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
        class="flex h-16 shrink-0 items-center gap-2 border-b border-sidebar-border/70 px-6 transition-[width,height] ease-linear group-has-[[data-collapsible=icon]]/sidebar-wrapper:h-12 md:px-4"
    >
        <div class="flex items-center gap-2">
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
        <form class="ml-auto" @submit.prevent="go">
            <input v-model="term" type="search" :placeholder="t('Search customers…')" class="h-8 w-44 rounded-md border bg-background px-2 text-sm md:w-64" />
        </form>
        <LanguageSwitch />
    </header>
</template>
