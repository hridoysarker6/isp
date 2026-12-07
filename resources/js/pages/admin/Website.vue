<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { OPTION_LABELS } from '@/lib/settingLabels';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Content {
    published: boolean; slogan: string; about: string; price_note: string; services: { title: string; description: string }[];
    phone: string; whatsapp: string; email: string; address: string; hours: string; facebook: string; hidden_packages: number[];
}
const props = defineProps<{
    content: Content;
    packages: { id: number; name: string; speed_down_kbps: number; price_minor: number }[];
    display_name: string; accent: string; logo_url: string | null; accents: string[];
}>();

const { t, n } = useI18n();
const page = usePage<SharedData>();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => (page.props.flash as string | null) ?? null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Website'), href: '/admin/website' }];
const area = 'w-full rounded-md border bg-background px-3 py-2 text-sm';

const form = useForm({
    ...props.content,
    services: props.content.services.map((s) => ({ ...s })),
    hidden_packages: [...props.content.hidden_packages],
    display_name: props.display_name,
    accent: props.accent,
});
const save = () => form.put(route('admin.website.update'), { preserveScroll: true });

const addService = () => form.services.push({ title: '', description: '' });
const shown = (id: number) => !form.hidden_packages.includes(id);
const toggle = (id: number) => {
    form.hidden_packages = shown(id) ? [...form.hidden_packages, id] : form.hidden_packages.filter((x) => x !== id);
};

const upload = (e: Event) => {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];
    if (file) router.post(route('admin.website.logo'), { logo: file }, { preserveScroll: true, forceFormData: true, onFinish: () => (input.value = '') });
};
const removeLogo = () => {
    if (confirm(t('Remove the logo?'))) router.delete(route('admin.website.logo.remove'), { preserveScroll: true });
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Website')" />
        <div class="max-w-3xl space-y-6 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-sm text-muted-foreground">{{ t('Your public page: anyone who opens your address sees it.') }}</p>
                <Button as-child size="sm" variant="outline"><a href="/" target="_blank">{{ t('View website') }}</a></Button>
            </div>
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user || errors.readonly" />

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Logo') }}</CardTitle></CardHeader>
                <CardContent class="flex flex-wrap items-center gap-4">
                    <img v-if="logo_url" :src="logo_url" alt="" class="h-16 max-w-48 rounded-md border object-contain p-1" />
                    <span v-else class="text-sm text-muted-foreground">{{ t('No logo yet') }}</span>
                    <div class="space-y-1">
                        <input type="file" accept="image/png,image/jpeg,image/webp" class="text-sm" @change="upload" />
                        <p class="text-xs text-muted-foreground">{{ t('PNG, JPG or WEBP, at most 1 MB.') }}</p>
                        <InputError :message="errors.logo" />
                    </div>
                    <Button v-if="logo_url" type="button" size="sm" variant="outline" @click="removeLogo">{{ t('Remove') }}</Button>
                </CardContent>
            </Card>

            <form class="space-y-6" @submit.prevent="save">
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Name and message') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-3">
                        <label class="flex items-center gap-2 text-sm"><input v-model="form.published" type="checkbox" />{{ t('Show the public page') }}</label>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div class="space-y-1"><Label for="display_name">{{ t('Name shown on screens') }}</Label><Input id="display_name" v-model="form.display_name" maxlength="80" :placeholder="page.props.tenant?.name" /></div>
                            <div class="space-y-1">
                                <Label for="accent">{{ t('Main colour') }}</Label>
                                <select id="accent" v-model="form.accent" :class="area"><option v-for="a in accents" :key="a" :value="a">{{ t(OPTION_LABELS[a] ?? a) }}</option></select>
                            </div>
                        </div>
                        <div class="space-y-1"><Label for="slogan">{{ t('Slogan') }}</Label><Input id="slogan" v-model="form.slogan" maxlength="120" /><InputError :message="form.errors.slogan" /></div>
                        <div class="space-y-1"><Label for="about">{{ t('About us') }}</Label><textarea id="about" v-model="form.about" rows="4" maxlength="1500" :class="area" /><InputError :message="form.errors.about" /></div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Our services') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-3">
                        <div v-for="(s, i) in form.services" :key="i" class="flex flex-wrap items-start gap-2">
                            <Input v-model="s.title" class="w-full sm:w-52" maxlength="80" :placeholder="t('Service name')" />
                            <Input v-model="s.description" class="min-w-0 flex-1" maxlength="300" :placeholder="t('Short description')" />
                            <Button type="button" size="sm" variant="ghost" @click="form.services.splice(i, 1)">{{ t('Remove') }}</Button>
                        </div>
                        <Button v-if="form.services.length < 12" type="button" size="sm" variant="outline" @click="addService">{{ t('Add a service') }}</Button>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Packages on the website') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-2 text-sm">
                        <p class="text-muted-foreground">{{ t('Names, speeds and prices come from the Packages page.') }}</p>
                        <label v-for="p in packages" :key="p.id" class="flex items-center gap-2">
                            <input type="checkbox" :checked="shown(p.id)" @change="toggle(p.id)" />
                            <span>{{ p.name }}</span>
                            <span class="text-muted-foreground">{{ n(p.speed_down_kbps / 1000) }} Mbps · ৳{{ n(Math.round(p.price_minor / 100)) }}</span>
                        </label>
                        <p v-if="!packages.length">{{ t('No active packages yet.') }}</p>
                        <div class="space-y-1 pt-2"><Label for="price_note">{{ t('Note under the prices') }}</Label><Input id="price_note" v-model="form.price_note" maxlength="200" /></div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Contact') }}</CardTitle></CardHeader>
                    <CardContent class="grid gap-3 sm:grid-cols-2">
                        <div class="space-y-1"><Label for="phone">{{ t('Phone') }}</Label><Input id="phone" v-model="form.phone" maxlength="40" /><InputError :message="form.errors.phone" /></div>
                        <div class="space-y-1"><Label for="whatsapp">WhatsApp</Label><Input id="whatsapp" v-model="form.whatsapp" maxlength="20" placeholder="01XXXXXXXXX" /><InputError :message="form.errors.whatsapp" /></div>
                        <div class="space-y-1"><Label for="email">{{ t('Email') }}</Label><Input id="email" v-model="form.email" type="email" maxlength="120" /><InputError :message="form.errors.email" /></div>
                        <div class="space-y-1"><Label for="hours">{{ t('Office hours') }}</Label><Input id="hours" v-model="form.hours" maxlength="100" /></div>
                        <div class="space-y-1 sm:col-span-2"><Label for="address">{{ t('Address') }}</Label><Input id="address" v-model="form.address" maxlength="250" /></div>
                        <div class="space-y-1 sm:col-span-2"><Label for="facebook">{{ t('Facebook page link') }}</Label><Input id="facebook" v-model="form.facebook" maxlength="200" placeholder="https://facebook.com/..." /><InputError :message="form.errors.facebook" /></div>
                    </CardContent>
                </Card>

                <Button :disabled="form.processing">{{ t('Save') }}</Button>
            </form>
        </div>
    </AppLayout>
</template>
