<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Wallet } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { uuid } from '@/lib/uuid';
import { store } from '@/routes/credits';
import type { Amount } from '@/types';

defineProps<{
    balance: Amount;
}>();

const emit = defineEmits<{
    purchased: [];
}>();

// One id per purchase: a double click or a resent request repeats the same id, which
// the server adds only once. A new id is made only after a purchase went through.
const form = useForm({ purchase_id: uuid() });

function buy(): void {
    form.submit(store(), {
        preserveScroll: true,
        // Keep the rest of the page (a prompt being typed) as it is.
        preserveState: true,
        onSuccess: () => {
            form.purchase_id = uuid();
            emit('purchased');
        },
        // A refused id (already used elsewhere) would be refused again: take a new one.
        onError: () => (form.purchase_id = uuid()),
    });
}
</script>

<template>
    <div class="flex flex-wrap items-center gap-3 rounded-lg border px-4 py-3">
        <Wallet class="size-4 text-muted-foreground" aria-hidden="true" />
        <p class="text-sm">
            Balance
            <span
                class="font-semibold tabular-nums"
                :title="`$${balance.exact}`"
                data-test="balance"
                >{{ balance.formatted }}</span
            >
        </p>
        <Button
            type="button"
            variant="outline"
            size="sm"
            class="ml-auto"
            :disabled="form.processing"
            @click="buy"
        >
            Buy credits
        </Button>
        <InputError class="w-full" :message="form.errors.purchase_id" />
    </div>
</template>
