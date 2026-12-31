<script setup>
import { Link, router } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import EmptyState from '../../Components/EmptyState.vue';
import StatCard from '../../Components/StatCard.vue';
import RankingTable from '../../Components/RankingTable.vue';

defineOptions({ layout: AppLayout });

defineProps({
    year: Number,
    availableYears: Array,
    totalDistance: Number,
    participantsCount: Number,
    totalTorcoins: Number,
    rankings: Array,
});

function goToYear(event) {
    router.get(`/stat/year/${event.target.value}`, {}, { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-extrabold text-brand-950">Рейтинг {{ year }} року</h1>

            <select
                aria-label="Рік рейтингу"
                :value="year"
                class="min-h-11 rounded-xl border border-brand-100 bg-white px-3 py-2 text-base text-slate-700 focus:border-brand-400 focus:outline-none focus:ring-2 focus:ring-brand-600"
                @change="goToYear"
            >
                <option v-for="y in availableYears" :key="y" :value="y">{{ y }}</option>
            </select>
        </div>

        <div data-reveal class="grid gap-3 min-[22.5rem]:grid-cols-[1fr_1fr] md:grid-cols-[1.5fr_1fr_1fr] lg:grid-cols-3">
            <StatCard label="Дистанція" :value="totalDistance" :decimals="2" suffix=" км" class="min-[22.5rem]:col-span-2 md:col-span-1" />
            <StatCard label="Учасників" :value="participantsCount" />
            <StatCard label="Torcoins" :value="totalTorcoins" :decimals="2" />
        </div>

        <EmptyState
            v-if="!rankings.length"
            :title="`За ${year} рік поки немає результатів`"
            description="1 січня починається новий річний залік. Попередні заїзди зберігаються в історії клубу."
        >
            <Link
                v-if="availableYears.includes(year - 1)"
                :href="`/stat/year/${year - 1}`"
                class="mt-5 rounded-xl bg-brand-600 px-4 py-3 text-sm font-bold text-white transition hover:bg-brand-700"
            >
                Підсумки {{ year - 1 }} року
            </Link>
        </EmptyState>
        <RankingTable v-else :rows="rankings" :distance-decimals="2" :show-torcoins="true" />
    </div>
</template>
