<script setup>
// « Meilleurs props du jour » NBA : sélections figées au relevé Stake, puis leur résultat.
import { computed, ref, watch } from 'vue';
import MatchService from '@/service/MatchService';

const props = defineProps({ date: { type: String, required: true } });

const STATS = {
    points: 'points', rebounds: 'rebonds', assists: 'passes', threes: 'tirs à 3 points',
    pra: 'pts + reb + passes', pr: 'points + rebonds', pa: 'points + passes', ra: 'rebonds + passes',
};
const RESULTS = { win: '✅', lost: '❌', void: 'Pas joué', pending: '–' };

const picks = ref([]);
const record = ref(null);
const open = ref(true);

watch(() => props.date, async (date) => {
    try {
        const res = await MatchService.getNbaPicks(date);
        if (date !== props.date) return;
        picks.value = res.picks ?? [];
        record.value = res.record;
    } catch {
        picks.value = [];
    }
}, { immediate: true });

const fr = (n) => String(n).replace('.', ',');
const captured = computed(() => picks.value.map((p) => p.captured_at).sort().at(-1)?.slice(11, 16).replace(':', ' h '));
</script>

<template>
    <div v-if="picks.length" class="mb-4 rounded-lg border border-surface-200 dark:border-surface-700 bg-surface-0 dark:bg-surface-900 p-4 flex flex-col gap-3">
        <button type="button" class="flex items-center gap-2 text-left font-semibold" :aria-expanded="open" @click="open = !open">
            <i :class="['pi text-xs', open ? 'pi-chevron-down' : 'pi-chevron-right']"></i>
            🏀 Meilleurs props NBA du jour ({{ picks.length }})
        </button>
        <template v-if="open">
            <p class="text-xs text-surface-500">
                En test, sans preuve de gain. Cotes Stake relevées à {{ captured }} : vérifie-les avant de parier.
                <template v-if="record?.settled">
                    Bilan : {{ record.won }} gagnés sur {{ record.settled }} ({{ fr(record.expected) }} attendus),
                    {{ record.profit >= 0 ? '+' : '−' }}{{ fr(Math.abs(record.profit)) }} pour 1 misé à chaque fois.
                </template>
                <template v-else>Aucun résultat pour l'instant.</template>
            </p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-xs text-surface-500 text-right">
                            <th class="text-left font-medium py-1">Pari</th>
                            <th class="text-left font-medium px-2">Match</th>
                            <th class="font-medium px-2">Cote</th>
                            <th class="font-medium px-2 whitespace-nowrap" title="Chance estimée par le calcul">Chance</th>
                            <th class="font-medium px-2 whitespace-nowrap" title="Chance que demande la cote pour ne pas perdre d'argent">Il faut</th>
                            <th class="font-medium px-2">Écart</th>
                            <th class="font-medium px-2">Résultat</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="p in picks" :key="`${p.event_id}-${p.player}`" class="border-t border-surface-200 dark:border-surface-800 text-right tabular-nums">
                            <td class="text-left py-2 whitespace-nowrap"><span class="font-medium">{{ p.player }}</span>, {{ p.side === 'over' ? 'plus' : 'moins' }} de {{ fr(p.line) }} {{ STATS[p.stat] }}</td>
                            <td class="text-left px-2 whitespace-nowrap text-surface-500">{{ p.time }} {{ p.match }}</td>
                            <td class="px-2">{{ fr(p.odds.toFixed(2)) }}</td>
                            <td class="px-2 whitespace-nowrap">{{ Math.round(100 * p.prob) }} %</td>
                            <td class="px-2 whitespace-nowrap">{{ Math.round(100 / p.odds) }} %</td>
                            <td class="px-2 text-green-600 dark:text-green-400 font-semibold">+{{ Math.round(100 * p.edge) }}</td>
                            <td class="px-2 whitespace-nowrap">{{ RESULTS[p.result] }}<template v-if="p.actual !== null"> {{ p.actual }}</template></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>
    </div>
</template>
