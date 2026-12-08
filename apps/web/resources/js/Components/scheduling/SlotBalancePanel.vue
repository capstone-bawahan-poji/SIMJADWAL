<script setup lang="ts">
import { programTone } from '@/lib/programTone';
import type { RoomSlotGrid } from '@/types/models';
import { ChevronDown } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

/**
 * Availability versus need (the "kebutuhan vs ketersediaan" sheet a faculty keeps by hand): cells
 * the faculty can hand out against meetings its programs need, per room tier and slot type. A tier
 * is a room capacity; a class needs the smallest tier that seats it, and a bigger room may host a
 * smaller class but not the other way round. Holders come from the page, so unsaved changes count.
 */
const props = defineProps<{
    grid: RoomSlotGrid;
    holderOf: (cellKey: string) => number | null;
}>();

type SlotType = 2 | 3;
type Counts = Record<number, Record<SlotType, number>>;

const TYPES: { type: SlotType; label: string; sessions: string }[] = [
    { type: 3, label: '3 SKS', sessions: 'sesi 1 & 3' },
    { type: 2, label: '2 & 4 SKS', sessions: 'sesi 2 & 4' },
];

const OPEN_KEY = 'slot-balance-open';

/** Collapsed by default to keep the page short; the viewer's choice is remembered in this browser. */
function readOpen(): boolean {
    try {
        return window.localStorage.getItem(OPEN_KEY) === '1';
    } catch {
        return false;
    }
}

const open = ref(readOpen());
watch(open, (value) => {
    try {
        window.localStorage.setItem(OPEN_KEY, value ? '1' : '0');
    } catch {
        // Storage blocked: the panel still opens and closes, it just forgets.
    }
});
const showPrograms = ref(false);

const tiers = computed(() => [...props.grid.tiers].sort((a, b) => a - b));
const tiersDesc = computed(() => [...tiers.value].reverse());

function emptyCounts(): Counts {
    return Object.fromEntries(tiers.value.map((tier) => [tier, { 2: 0, 3: 0 }])) as Counts;
}

const roomsPerTier = computed(() => {
    const counts = new Map<number, number>();
    for (const room of props.grid.rooms) counts.set(room.capacity, (counts.get(room.capacity) ?? 0) + 1);
    return counts;
});

/**
 * Cells the faculty can hand out (not TPB, not another faculty), how many of them sit in shared
 * rooms other faculties also draw from, and the cells handed out, in total and per program.
 */
const supply = computed(() => {
    const available = emptyCounts();
    const given = emptyCounts();
    const shared: Record<SlotType, number> = { 2: 0, 3: 0 };
    const byProgram = new Map<number, Counts>();
    const statusOf = new Map(props.grid.cells.map((cell) => [`${cell.time_slot_id}:${cell.room_id}`, cell.status]));
    for (const room of props.grid.rooms) {
        for (const slot of props.grid.time_slots) {
            const key = `${slot.id}:${room.id}`;
            const status = statusOf.get(key);
            if (status === 'tpb' || status === 'other_faculty' || status === 'conflict') continue;
            const type = slot.type as SlotType;
            available[room.capacity][type]++;
            if (room.faculty_id === null) shared[type]++;
            const holder = props.holderOf(key);
            if (holder === null) continue;
            given[room.capacity][type]++;
            if (!byProgram.has(holder)) byProgram.set(holder, emptyCounts());
            byProgram.get(holder)![room.capacity][type]++;
        }
    }
    return { available, given, shared, byProgram };
});

function needOf(program: RoomSlotGrid['study_programs'][number]): Counts {
    const counts = emptyCounts();
    for (const [tier, byType] of Object.entries(program.required_by_tier ?? {})) {
        for (const type of [2, 3] as const) {
            if (counts[Number(tier)]) counts[Number(tier)][type] += byType[type] ?? 0;
        }
    }
    return counts;
}

const demand = computed(() => {
    const total = emptyCounts();
    for (const program of props.grid.study_programs) {
        const need = needOf(program);
        for (const tier of tiers.value) for (const { type } of TYPES) total[tier][type] += need[tier][type];
    }
    return total;
});

const unfit = computed(() => props.grid.study_programs.filter((program) => program.unfit_meetings > 0));

function total(counts: Counts, type: SlotType): number {
    return tiers.value.reduce((sum, tier) => sum + counts[tier][type], 0);
}

/**
 * Meetings left without a room after letting spare big rooms host smaller classes: walk the tiers
 * from the biggest down, carrying the surplus to the next smaller tier. Per tier, so a program
 * sees which class size is short.
 */
function shortages(have: Counts, need: Counts, type: SlotType): Record<number, number> {
    const short: Record<number, number> = {};
    let carry = 0;
    for (const tier of tiersDesc.value) {
        const left = have[tier][type] + carry - need[tier][type];
        short[tier] = Math.max(0, -left);
        carry = Math.max(0, left);
    }
    return short;
}

/**
 * The faculty's cells against the meetings, smallest rooms first: classes a tier cannot seat move
 * up to the next bigger tier and use its spare cells. Only what the biggest tier cannot take is a
 * real shortage; what each tier has left after that stays with the faculty.
 */
const balance = computed(() => TYPES.map(({ type, label, sessions }) => {
    let carry = 0;
    const rows = tiers.value.map((tier) => {
        const available = supply.value.available[tier][type];
        const need = demand.value[tier][type];
        const own = available - need;
        let left = 0;
        if (own >= 0) {
            const taken = Math.min(own, carry);
            carry -= taken;
            left = own - taken;
        } else {
            carry += -own;
        }
        return { tier, rooms: roomsPerTier.value.get(tier) ?? 0, available, need, moved: Math.max(0, -own), left };
    });
    return {
        type,
        label,
        sessions,
        rows: rows.filter((row) => row.available || row.need),
        available: total(supply.value.available, type),
        shared: supply.value.shared[type],
        need: total(demand.value, type),
        given: total(supply.value.given, type),
        short: carry,
        left: rows.reduce((sum, row) => sum + row.left, 0),
    };
}));

/** Tiers some program needs, per type: the other columns would only hold dashes. */
const neededTiers = computed(() => Object.fromEntries(TYPES.map(({ type }) => [type, tiers.value.filter((tier) => demand.value[tier][type] > 0)])) as Record<SlotType, number[]>);

const programRows = computed(() => [...props.grid.study_programs].sort((a, b) => a.code.localeCompare(b.code)).map((program) => {
    const need = needOf(program);
    const have = supply.value.byProgram.get(program.id) ?? emptyCounts();
    const short = Object.fromEntries(TYPES.map(({ type }) => [type, shortages(have, need, type)])) as Record<SlotType, Record<number, number>>;
    const started = TYPES.some(({ type }) => total(have, type) > 0);
    return { program, need, have, short, started };
}));

function cellTone(row: (typeof programRows.value)[number], type: SlotType, tier: number): string {
    if (!row.need[tier][type] && !row.have[tier][type]) return 'text-gray-300';
    if (!row.started) return 'text-gray-500';
    return row.short[type][tier] ? 'bg-amber-50 font-semibold text-amber-800' : 'text-green-700';
}
</script>

<template>
    <section class="rounded-lg border border-gray-200 bg-white" aria-labelledby="slot-balance-title">
        <button
            type="button"
            class="flex w-full flex-wrap items-center gap-x-4 gap-y-2 rounded-lg px-4 py-3 text-left hover:bg-gray-50"
            :aria-expanded="open"
            aria-controls="slot-balance-body"
            @click="open = !open"
        >
            <h2 id="slot-balance-title" class="text-base font-bold text-gray-900">Ketersediaan &amp; Kebutuhan Slot</h2>
            <span class="flex flex-wrap gap-2">
                <span
                    v-for="item in balance"
                    :key="item.type"
                    class="rounded-full px-2.5 py-0.5 text-xs font-medium tabular-nums"
                    :class="item.short ? 'bg-amber-100 text-amber-900' : 'bg-green-50 text-green-800'"
                >{{ item.label }}: {{ item.short ? `kurang ${item.short}` : `sisa ${item.left}` }}</span>
            </span>
            <span class="ml-auto inline-flex items-center gap-1 text-sm font-medium text-primary">
                {{ open ? 'Sembunyikan' : 'Rincian' }}
                <ChevronDown class="size-4 transition-transform" :class="open ? 'rotate-180' : ''" aria-hidden="true" />
            </span>
        </button>

        <div v-if="open" id="slot-balance-body" class="border-t border-gray-100 p-4">
            <p class="text-sm text-gray-600">
                Sel kosong dibanding pertemuan per minggu yang dibutuhkan prodi. Sisa termasuk ruang bersama, yang juga dipakai fakultas lain.
            </p>

            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                <article v-for="item in balance" :key="item.type" class="rounded-lg border border-gray-200">
                    <header class="flex items-center justify-between gap-3 px-4 pt-4">
                        <h3 class="text-sm font-semibold text-gray-900">{{ item.label }} <span class="font-normal text-gray-500">({{ item.sessions }})</span></h3>
                        <span
                            class="rounded-full px-2.5 py-0.5 text-xs font-semibold"
                            :class="item.short ? 'bg-amber-100 text-amber-900' : 'bg-green-50 text-green-800'"
                        >{{ item.short ? `Kurang ${item.short} sel` : 'Cukup' }}</span>
                    </header>

                    <dl class="grid grid-cols-4 gap-2 px-4 py-4">
                        <div>
                            <dt class="text-xs text-gray-500">Tersedia</dt>
                            <dd class="text-xl font-semibold tabular-nums text-gray-900">{{ item.available }}</dd>
                            <dd class="text-[11px] text-gray-500">{{ item.shared }} di ruang bersama</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-gray-500">Butuh</dt>
                            <dd class="text-xl font-semibold tabular-nums text-gray-900">{{ item.need }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-gray-500">Dibagi</dt>
                            <dd class="text-xl font-semibold tabular-nums text-primary">{{ item.given }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-gray-500">{{ item.short ? 'Kurang' : 'Sisa' }}</dt>
                            <dd class="text-xl font-semibold tabular-nums" :class="item.short ? 'text-amber-700' : 'text-green-700'">{{ item.short || item.left }}</dd>
                        </div>
                    </dl>

                    <table class="w-full border-t border-gray-100 text-sm tabular-nums">
                        <caption class="sr-only">{{ item.label }} per kapasitas ruang</caption>
                        <thead class="text-xs text-gray-500">
                            <tr>
                                <th scope="col" class="px-4 py-2 text-left font-medium">Kapasitas</th>
                                <th scope="col" class="px-2 py-2 text-right font-medium">Butuh</th>
                                <th scope="col" class="px-2 py-2 text-right font-medium">Tersedia</th>
                                <th scope="col" class="px-4 py-2 text-right font-medium">Sisa</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="row in item.rows" :key="row.tier">
                                <th scope="row" class="px-4 py-2 text-left font-medium text-gray-900">
                                    {{ row.tier }} kursi <span class="font-normal text-gray-500">· {{ row.rooms }} ruang</span>
                                    <span v-if="row.moved" class="block text-xs font-normal text-sky-700">{{ row.moved }} kelas pindah ke ruang lebih besar</span>
                                </th>
                                <td class="px-2 py-2 text-right text-gray-900">{{ row.need }}</td>
                                <td class="px-2 py-2 text-right text-gray-600">{{ row.available }}</td>
                                <td class="px-4 py-2 text-right font-semibold" :class="row.left ? 'text-gray-900' : 'text-gray-400'">{{ row.left }}</td>
                            </tr>
                        </tbody>
                    </table>

                    <p v-if="item.short" class="border-t border-amber-100 bg-amber-50 px-4 py-2.5 text-xs text-amber-900">
                        Ruang terbesar pun penuh. Tempatkan {{ item.short }} pertemuan di sesi lain atau minta ruang ke TPB Pusat.
                    </p>
                </article>
            </div>

            <p v-if="unfit.length" class="mt-4 rounded-md bg-red-50 px-3 py-2 text-xs text-red-800">
                Kelas berikut tidak muat di ruang mana pun:
                {{ unfit.map((program) => `${program.code} ${program.unfit_meetings} pertemuan`).join(', ') }}. Kecilkan kapasitas kelas atau tambah kelas paralel.
            </p>

            <button
                type="button"
                class="mt-4 inline-flex items-center gap-1 text-sm font-medium text-primary hover:underline"
                :aria-expanded="showPrograms"
                aria-controls="slot-balance-programs"
                @click="showPrograms = !showPrograms"
            >
                {{ showPrograms ? 'Sembunyikan per prodi' : 'Lihat per prodi' }}
                <ChevronDown class="size-4 transition-transform" :class="showPrograms ? 'rotate-180' : ''" aria-hidden="true" />
            </button>

            <div v-if="showPrograms" id="slot-balance-programs" class="mt-3 overflow-x-auto">
                <table class="w-full min-w-[560px] text-center text-xs tabular-nums">
                    <caption class="sr-only">Sel dibagi dan dibutuhkan per program studi</caption>
                    <thead class="text-gray-500">
                        <tr>
                            <th scope="col" rowspan="2" class="px-2 py-1.5 text-left align-bottom font-medium">Prodi</th>
                            <th
                                v-for="item in TYPES"
                                :key="item.type"
                                scope="colgroup"
                                :colspan="neededTiers[item.type].length + 1"
                                class="border-l border-gray-100 px-2 py-1.5 font-semibold text-gray-700"
                            >{{ item.label }}</th>
                        </tr>
                        <tr>
                            <template v-for="item in TYPES" :key="item.type">
                                <th scope="col" class="border-l border-gray-100 px-2 py-1 font-medium">Total</th>
                                <th v-for="tier in neededTiers[item.type]" :key="tier" scope="col" class="px-2 py-1 font-medium">{{ tier }}</th>
                            </template>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <tr v-for="row in programRows" :key="row.program.id">
                            <th scope="row" class="px-2 py-1.5 text-left font-medium text-gray-900">
                                <span class="flex items-center gap-2">
                                    <span class="size-2.5 shrink-0 rounded-sm" :class="programTone(row.program.code).dot" aria-hidden="true" />
                                    {{ row.program.code }}
                                    <span v-if="!row.started" class="font-normal text-gray-400">belum dibagi</span>
                                </span>
                            </th>
                            <template v-for="item in TYPES" :key="item.type">
                                <td class="border-l border-gray-100 px-2 py-1.5 font-semibold text-gray-900">{{ total(row.have, item.type) }}/{{ total(row.need, item.type) }}</td>
                                <td
                                    v-for="tier in neededTiers[item.type]"
                                    :key="tier"
                                    class="px-2 py-1.5"
                                    :class="cellTone(row, item.type, tier)"
                                    :title="row.started && row.short[item.type][tier] ? `Kurang ${row.short[item.type][tier]} sel` : undefined"
                                >{{ row.have[tier][item.type] || row.need[tier][item.type] ? `${row.have[tier][item.type]}/${row.need[tier][item.type]}` : '-' }}</td>
                            </template>
                        </tr>
                    </tbody>
                </table>
                <p class="mt-2 text-left text-xs text-gray-500">Dibagi/butuh per kapasitas kursi. Kuning berarti masih kurang.</p>
            </div>
        </div>
    </section>
</template>
