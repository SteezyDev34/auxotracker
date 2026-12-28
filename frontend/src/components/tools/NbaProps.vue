<script setup>
// Analyse des props joueurs d'un match NBA (calculée par NbaPropsService côté API).
import { computed, onMounted, ref } from 'vue';
import MatchService from '@/service/MatchService';
import Select from 'primevue/select';
import InputNumber from 'primevue/inputnumber';

const props = defineProps({ eventId: { type: Number, required: true } });

const STATS = [
    { value: 'points', label: 'Points' },
    { value: 'rebounds', label: 'Rebonds' },
    { value: 'assists', label: 'Passes' },
    { value: 'threes', label: '3 points marqués' },
    { value: 'pra', label: 'Points + rebonds + passes' },
    { value: 'pr', label: 'Points + rebonds' },
    { value: 'pa', label: 'Points + passes' },
    { value: 'ra', label: 'Rebonds + passes' },
];
const POSITIONS = { PG: 'meneurs', SG: 'arrières', SF: 'ailiers', PF: 'ailiers forts', C: 'pivots', G: 'arrières', F: 'ailiers' };

const data = ref(null);
const error = ref(null);
const stat = ref('pra');
const openPlayer = ref(null);
const lines = ref({}); // lignes saisies : "joueur-stat" => valeur

onMounted(async () => {
    try {
        data.value = await MatchService.getNbaProps(props.eventId);
    } catch {
        error.value = "Impossible de charger l'analyse des joueurs.";
    }
});

const teams = computed(() => (data.value ? [data.value.teams.home, data.value.teams.away] : []));
const empty = computed(() => teams.value.every((t) => !t.players.length));

const key = (player) => `${player.id}-${stat.value}`;
const lineOf = (player) => lines.value[key(player)] ?? player.stats[stat.value].line;
const over = (values, line) => values.filter((v) => v > line).length;
const ordinal = (n) => (n === 1 ? '1re' : `${n}e`);
const fr = (n) => String(n).replace('.', ',');

function rate(values, line) {
    return values.length ? Math.round((100 * over(values, line)) / values.length) : null;
}
function rateClass(percent) {
    if (percent === null) return 'text-surface-400';
    if (percent >= 70) return 'text-green-600 dark:text-green-400 font-semibold';
    if (percent <= 30) return 'text-red-600 dark:text-red-400';
    return '';
}
function rankClass(opponent) {
    if (!opponent) return '';
    if (opponent.rank <= 10) return 'text-green-600 dark:text-green-400 font-semibold';
    if (opponent.rank > opponent.of - 10) return 'text-red-600 dark:text-red-400';
    return '';
}
const opponentOf = (team) => teams.value.find((t) => t.id !== team.id);

/** Arguments pour et contre le « plus de », tirés des chiffres. */
function reasons(player, team) {
    const s = player.stats[stat.value];
    const line = lineOf(player);
    const opponent = opponentOf(team);
    const list = [];
    const last10 = s.values.slice(0, 10);
    const hits = over(last10, line);
    list.push({ good: hits >= 7 ? true : hits <= 3 ? false : null, text: `Plus de ${fr(line)} dans ${hits} de ses ${last10.length} derniers matchs, moyenne ${fr(s.last10)}.` });
    if (s.opponent) {
        const o = s.opponent;
        const good = o.rank <= 10 ? true : o.rank > o.of - 10 ? false : null;
        list.push({ good, text: `Contre ${opponent.name}, les ${POSITIONS[player.position] ?? 'joueurs de ce poste'} font ${fr(Math.abs(Math.round(o.diff)))} % de ${o.diff >= 0 ? 'plus' : 'moins'} que d'habitude : ${ordinal(o.rank)} défense la plus généreuse sur ${o.of}.` });
    }
    if (s.vs_weak.length >= 3) {
        const h = over(s.vs_weak, line);
        list.push({ good: h / s.vs_weak.length >= 0.7 ? true : h / s.vs_weak.length <= 0.3 ? false : null, text: `Contre les 10 équipes qui concèdent le plus à son poste : ligne dépassée ${h} fois sur ${s.vs_weak.length}.` });
    }
    const c = opponent?.concedes;
    if (c && ['rebounds', 'pra', 'pr', 'ra'].includes(stat.value) && c.rebounds.rank <= 10) {
        list.push({ good: true, text: `${opponent.name} laisse beaucoup de rebonds : ${fr(c.rebounds.avg)} par match (${ordinal(c.rebounds.rank)}).` });
    }
    if (c && ['points', 'pra', 'pr', 'pa'].includes(stat.value) && c.free_throws.rank <= 10 && player.ft_share >= 18) {
        list.push({ good: true, text: `${player.ft_share} % de ses points viennent des lancers francs, et ${opponent.name} en accorde beaucoup (${ordinal(c.free_throws.rank)}).` });
    }
    const delta = player.minutes_last5 - player.minutes;
    if (Math.abs(delta) >= 3) {
        list.push({ good: delta > 0, text: `Temps de jeu en ${delta > 0 ? 'hausse' : 'baisse'} : ${fr(player.minutes_last5)} min sur 5 matchs, ${fr(player.minutes)} sur 10.` });
    }
    if (team.rest_days === 1) list.push({ good: false, text: `${team.name} a joué la veille.` });
    if (opponent?.rest_days === 1) list.push({ good: true, text: `${opponent.name} a joué la veille.` });
    return list;
}
</script>

<template>
    <div class="px-4 py-4 bg-surface-50 dark:bg-surface-900/60 flex flex-col gap-4">
        <div v-if="error" class="text-sm text-red-600">{{ error }}</div>
        <div v-else-if="!data" class="text-sm text-surface-500"><i class="pi pi-spin pi-spinner mr-2"></i>Chargement des joueurs...</div>
        <div v-else-if="empty" class="text-sm text-surface-500">Pas encore assez de matchs enregistrés pour analyser ces joueurs.</div>

        <template v-else>
            <div class="flex flex-wrap items-center gap-3">
                <Select v-model="stat" :options="STATS" optionLabel="label" optionValue="value" class="w-64" aria-label="Statistique" />
                <span class="text-xs text-surface-500">La ligne proposée est la valeur habituelle du joueur : remplace-la par celle du bookmaker.</span>
            </div>

            <div v-for="team in teams" :key="team.id" class="flex flex-col gap-2">
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <span class="font-semibold">{{ team.name }}</span>
                    <span v-if="team.rest_days === 1" class="text-xs px-2 py-0.5 rounded bg-orange-100 text-orange-700 dark:bg-orange-900/40 dark:text-orange-300">a joué la veille</span>
                    <span v-if="team.absences.length" class="text-xs text-surface-500">
                        Absents ou incertains : {{ team.absences.map((a) => a.name).join(', ') }}
                    </span>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-xs text-surface-500 text-right">
                                <th class="text-left font-medium py-1">Joueur</th>
                                <th class="font-medium px-2">Min</th>
                                <th class="font-medium px-2">Ligne</th>
                                <th class="font-medium px-2">Saison</th>
                                <th class="font-medium px-2">10 dern.</th>
                                <th class="font-medium px-2">5 dern.</th>
                                <th class="font-medium px-2 whitespace-nowrap">Dépassée (10)</th>
                                <th class="font-medium px-2 whitespace-nowrap">Dépassée (saison)</th>
                                <th class="font-medium px-2 whitespace-nowrap">Rang adversaire</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template v-for="player in team.players" :key="player.id">
                                <tr class="border-t border-surface-200 dark:border-surface-800 text-right tabular-nums" :class="{ 'opacity-50': player.absent }">
                                    <td class="text-left py-2 whitespace-nowrap">
                                        <button type="button" class="font-medium hover:text-primary-500" :aria-expanded="openPlayer === player.id"
                                                @click="openPlayer = openPlayer === player.id ? null : player.id">
                                            <i :class="['pi text-xs mr-1', openPlayer === player.id ? 'pi-chevron-down' : 'pi-chevron-right']"></i>{{ player.name }}
                                        </button>
                                        <span class="text-xs text-surface-500 ml-1">{{ player.position }}</span>
                                        <span v-if="player.absent" class="text-xs text-red-600 ml-1">absent ou incertain</span>
                                    </td>
                                    <td class="px-2">{{ Math.round(player.minutes) }}</td>
                                    <td class="px-2">
                                        <InputNumber :modelValue="lineOf(player)" @update:modelValue="(v) => (lines[key(player)] = v)" :min="0.5" :step="1"
                                                     :maxFractionDigits="1" locale="fr-FR" inputClass="w-16 text-right text-sm py-1" :aria-label="`Ligne de ${player.name}`" />
                                    </td>
                                    <td class="px-2">{{ fr(player.stats[stat].season) }}</td>
                                    <td class="px-2">{{ fr(player.stats[stat].last10) }}</td>
                                    <td class="px-2">{{ fr(player.stats[stat].last5) }}</td>
                                    <td class="px-2" :class="rateClass(rate(player.stats[stat].values.slice(0, 10), lineOf(player)))">
                                        {{ over(player.stats[stat].values.slice(0, 10), lineOf(player)) }}/{{ Math.min(10, player.games) }}
                                    </td>
                                    <td class="px-2" :class="rateClass(rate(player.stats[stat].values, lineOf(player)))">
                                        {{ rate(player.stats[stat].values, lineOf(player)) }} %
                                    </td>
                                    <td class="px-2" :class="rankClass(player.stats[stat].opponent)">
                                        {{ player.stats[stat].opponent ? ordinal(player.stats[stat].opponent.rank) : '–' }}
                                    </td>
                                </tr>
                                <tr v-if="openPlayer === player.id">
                                    <td colspan="9" class="pb-3">
                                        <div class="flex flex-col gap-3 rounded border border-surface-200 dark:border-surface-700 bg-surface-0 dark:bg-surface-900 p-3">
                                            <ul class="flex flex-col gap-1">
                                                <li v-for="(r, i) in reasons(player, team)" :key="i" class="flex gap-2">
                                                    <span>{{ r.good === true ? '🟢' : r.good === false ? '🔴' : '⚪' }}</span><span>{{ r.text }}</span>
                                                </li>
                                            </ul>
                                            <div class="flex flex-wrap gap-1">
                                                <span v-for="(h, i) in player.history" :key="i"
                                                      :title="`${h.date} contre ${h.opponent}, ${h.minutes} min`"
                                                      :class="['text-xs px-2 py-1 rounded tabular-nums',
                                                               player.stats[stat].values[i] > lineOf(player) ? 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300'
                                                                                                             : 'bg-surface-100 text-surface-600 dark:bg-surface-800 dark:text-surface-300']">
                                                    {{ player.stats[stat].values[i] }}
                                                </span>
                                                <span class="text-xs text-surface-500 self-center">du plus récent au plus ancien</span>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>

            <p class="text-xs text-surface-500">
                Calculé sur {{ data.games_analysed }} matchs NBA. Rang adversaire : 1re = l'équipe contre qui les joueurs de ce poste dépassent le plus leur moyenne. Un bon historique ne garantit pas le résultat.
            </p>
        </template>
    </div>
</template>
