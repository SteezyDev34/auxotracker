<script setup>
// Analyse des props joueurs d'un match NBA (calculée par NbaPropsService côté API).
import { computed, onMounted, onUnmounted, ref } from 'vue';
import MatchService from '@/service/MatchService';
import { useAuth } from '@/composables/useAuth';
import Select from 'primevue/select';
import InputNumber from 'primevue/inputnumber';

const props = defineProps({ eventId: { type: Number, required: true } });
const emit = defineEmits(['odds-updated']);
const { isAdmin } = useAuth();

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
const showTable = ref(false);
const lines = ref({}); // lignes modifiées à la main : "joueur-stat" => valeur

onMounted(async () => {
    try {
        data.value = await MatchService.getNbaProps(props.eventId);
    } catch {
        error.value = "Impossible de charger l'analyse des joueurs.";
        return;
    }
    if (isAdmin.value) refreshOdds();
});

// Lecture des cotes Stake à la demande : le Mac les lit et les renvoie en quelques secondes.
const reading = ref(false);
const oddsMessage = ref('');
const canRefresh = ref(false);
let closed = false;
onUnmounted(() => (closed = true));

async function refreshOdds(force = false) {
    reading.value = true;
    oddsMessage.value = '';
    try {
        let state = await MatchService.requestNbaOdds(props.eventId, force);
        canRefresh.value = state.status !== 'closed';
        const waited = state.status === 'pending';
        while (state.status === 'pending' && !closed) {
            await new Promise((resolve) => setTimeout(resolve, 2000));
            state = await MatchService.getNbaOddsStatus(props.eventId);
        }
        if (closed) return;
        if (state.status === 'failed') oddsMessage.value = state.message;
        else if (state.status === 'done' && waited) {
            data.value = await MatchService.getNbaProps(props.eventId);
            emit('odds-updated');
        }
    } catch {
        oddsMessage.value = "Impossible de lire les cotes pour l'instant.";
    } finally {
        reading.value = false;
    }
}

const teams = computed(() => (data.value ? [data.value.teams.home, data.value.teams.away] : []));
const empty = computed(() => teams.value.every((t) => !t.players.length));

const key = (player) => `${player.id}-${stat.value}`;
const lineOf = (player) => lines.value[key(player)] ?? player.stats[stat.value].line;
// Cotes Stake du joueur, sauf si la ligne a été modifiée : elles ne correspondraient plus.
const stakeOf = (player) => {
    const s = player.stats[stat.value];
    return s.stake && lineOf(player) === s.line ? s.stake : null;
};
const percent = (p) => `${Math.round(100 * p)} %`;
const odds = (o) => (o ? fr(o.toFixed(2)) : '–');
/** Côté le plus intéressant : écart entre la chance estimée et celle que demande la cote. */
function edgeOf(player) {
    const s = stakeOf(player);
    if (!s || s.prob_over === null) return null;
    const sides = [
        { side: 'Plus', odds: s.over, prob: s.prob_over },
        { side: 'Moins', odds: s.under, prob: 1 - s.prob_over },
    ].filter((x) => x.odds > 1).map((x) => ({ ...x, edge: Math.round(100 * (x.prob - 1 / x.odds)) }));
    return sides.sort((a, b) => b.edge - a.edge)[0] ?? null;
}
const signed = (n) => (n > 0 ? `+${n}` : String(n).replace('-', '−'));
const linesAt = computed(() => data.value?.lines_at?.slice(11, 16).replace(':', ' h '));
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
const LABELS = {
    points: 'points', rebounds: 'rebonds', assists: 'passes', threes: 'tirs à 3 points',
    pra: 'points + rebonds + passes', pr: 'points + rebonds', pa: 'points + passes', ra: 'rebonds + passes',
};
/** Paris retenus par le calcul pour ce match, toutes statistiques confondues, le plus intéressant d'abord. */
const advised = computed(() => teams.value.flatMap((team) => team.players.flatMap((player) =>
    Object.entries(player.stats).filter(([, s]) => s.stake?.pick).map(([key, s]) => {
        const isOver = s.stake.pick === 'over';
        const o = isOver ? s.stake.over : s.stake.under;
        const prob = isOver ? s.stake.prob_over : 1 - s.stake.prob_over;
        return {
            key: `${player.id}-${key}`, player, team, odds: o, prob, need: 1 / o, edge: prob - 1 / o,
            bet: `${isOver ? 'Plus' : 'Moins'} de ${fr(s.line)} ${LABELS[key]}`,
            reasons: reasons(player, team, key, s.line, isOver).filter((r, i) => i === 0 || r.good !== null), // la forme récente, puis ce qui penche d'un côté
        };
    }))).sort((a, b) => b.edge - a.edge));
const pickOf = (player) => player.stats[stat.value].stake?.pick;

const opponentOf = (team) => teams.value.find((t) => t.id !== team.id);

/** Arguments pour (good) et contre un pari « plus de » ou « moins de », tirés des chiffres. */
function reasons(player, team, statKey = stat.value, line = lineOf(player), isOver = true) {
    const list = overReasons(player, team, statKey, line);
    if (isOver) return list;
    return list.map((r) => ({ good: r.good === null ? null : !r.good, text: r.under ?? r.text }));
}
function overReasons(player, team, statKey, line) {
    const s = player.stats[statKey];
    const opponent = opponentOf(team);
    const list = [];
    const last10 = s.values.slice(0, 10);
    const hits = over(last10, line);
    list.push({ good: hits >= 7 ? true : hits <= 3 ? false : null, text: `Plus de ${fr(line)} dans ${hits} de ses ${last10.length} derniers matchs, moyenne ${fr(s.last10)}.`,
        under: `Moins de ${fr(line)} dans ${last10.length - hits} de ses ${last10.length} derniers matchs, moyenne ${fr(s.last10)}.` });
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
    if (c && ['rebounds', 'pra', 'pr', 'ra'].includes(statKey) && c.rebounds.rank <= 10) {
        list.push({ good: true, text: `${opponent.name} laisse beaucoup de rebonds : ${fr(c.rebounds.avg)} par match (${ordinal(c.rebounds.rank)}).` });
    }
    if (c && ['points', 'pra', 'pr', 'pa'].includes(statKey) && c.free_throws.rank <= 10 && player.ft_share >= 18) {
        list.push({ good: true, text: `${player.ft_share} % de ses points viennent des lancers francs, et ${opponent.name} en accorde beaucoup (${ordinal(c.free_throws.rank)}).` });
    }
    const delta = player.minutes_last5 - player.minutes;
    if (Math.abs(delta) >= 3) {
        list.push({ good: delta > 0, text: `Temps de jeu en ${delta > 0 ? 'hausse' : 'baisse'} : ${fr(player.minutes_last5)} min sur 5 matchs, ${fr(player.minutes)} sur 10.` });
    }
    const bothTired = team.rest_days === 1 && opponent?.rest_days === 1;
    if (team.rest_days === 1 && !bothTired) list.push({ good: false, text: `${team.name} a joué la veille.` });
    if (opponent?.rest_days === 1 && !bothTired) list.push({ good: true, text: `${opponent.name} a joué la veille.` });
    return list;
}
</script>

<template>
    <div class="px-4 py-4 bg-surface-50 dark:bg-surface-900/60 flex flex-col gap-4">
        <div v-if="error" class="text-sm text-red-600">{{ error }}</div>
        <div v-else-if="!data" class="text-sm text-surface-500"><i class="pi pi-spin pi-spinner mr-2"></i>Chargement des joueurs...</div>
        <div v-else-if="empty" class="text-sm text-surface-500">Pas encore assez de matchs enregistrés pour analyser ces joueurs.</div>

        <template v-else>
            <section class="flex flex-col gap-3" aria-label="Paris conseillés">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <h3 class="font-semibold text-base m-0">🎯 Paris conseillés<template v-if="advised.length"> ({{ advised.length }})</template></h3>
                    <span v-if="reading" class="text-sm text-surface-500" role="status"><i class="pi pi-spin pi-spinner mr-2"></i>Lecture des cotes sur Stake...</span>
                    <button v-else-if="canRefresh" type="button" class="text-sm font-medium text-primary-600 dark:text-primary-400" @click="refreshOdds(true)">
                        <i class="pi pi-refresh text-xs mr-1"></i>Actualiser les cotes
                    </button>
                </div>
                <p v-if="oddsMessage" class="text-sm m-0 text-orange-700 dark:text-orange-300">{{ oddsMessage }}</p>

                <p v-if="!linesAt && reading" class="text-sm m-0 text-surface-500">Les conseils s'affichent dès que les cotes sont lues.</p>
                <p v-else-if="!linesAt" class="text-sm m-0">Aucun conseil pour ce match : les cotes Stake n'ont pas été relevées.</p>
                <p v-else-if="!advised.length" class="text-sm m-0">
                    Rien à jouer sur ce match : aucune cote n'est assez intéressante par rapport aux chiffres.
                </p>
                <template v-else>
                    <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        <article v-for="a in advised" :key="a.key" class="rounded-lg border border-surface-200 dark:border-surface-700 bg-surface-0 dark:bg-surface-900 p-3 flex flex-col gap-2">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <div class="font-semibold">{{ a.player.name }}</div>
                                    <div class="text-green-600 dark:text-green-400 font-semibold">{{ a.bet }}</div>
                                </div>
                                <div class="text-right shrink-0">
                                    <div class="text-lg font-semibold tabular-nums">{{ odds(a.odds) }}</div>
                                    <div class="text-xs text-surface-500">cote Stake</div>
                                </div>
                            </div>
                            <div class="text-sm tabular-nums">
                                <strong>{{ percent(a.prob) }}</strong> de chances estimées, il en faut {{ percent(a.need) }} pour être rentable
                            </div>
                            <div v-if="a.player.absent" class="text-sm text-red-600 dark:text-red-400">⚠️ Annoncé absent ou incertain : à éviter.</div>
                            <ul class="flex flex-col gap-1 text-sm m-0 p-0 list-none">
                                <li v-for="(r, i) in a.reasons" :key="i" class="flex gap-2"><span>{{ r.good === true ? '🟢' : r.good === false ? '🔴' : '⚪' }}</span><span>{{ r.text }}</span></li>
                            </ul>
                        </article>
                    </div>
                    <p class="text-xs text-surface-500 m-0">
                        Cotes relevées à {{ linesAt }} : vérifie sur Stake que la ligne et la cote n'ont pas changé. Sélection en test, sans preuve de gain.
                    </p>
                </template>
            </section>

            <button type="button" class="self-start text-sm font-medium text-primary-600 dark:text-primary-400" :aria-expanded="showTable" @click="showTable = !showTable">
                <i :class="['pi text-xs mr-1', showTable ? 'pi-chevron-down' : 'pi-chevron-right']"></i>Toutes les statistiques des joueurs
            </button>

            <template v-if="showTable">
            <div class="flex flex-wrap items-center gap-3">
                <Select v-model="stat" :options="STATS" optionLabel="label" optionValue="value" class="w-64" aria-label="Statistique" />
                <span v-if="linesAt" class="text-xs text-surface-500">Une ligne grisée n'est pas sur Stake : c'est la valeur habituelle du joueur.</span>
                <span v-else class="text-xs text-surface-500">La ligne est la valeur habituelle du joueur, pas celle de Stake. Tape celle que tu vois sur Stake pour recalculer.</span>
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
                                <template v-if="linesAt">
                                <th class="font-medium px-2 whitespace-nowrap">Cote + / −</th>
                                <th class="font-medium px-2 whitespace-nowrap" title="Chance estimée de dépasser la ligne">Chance +</th>
                                <th class="font-medium px-2" title="Chance estimée moins celle que demande la cote, pour le côté le plus intéressant">Écart</th>
                                </template>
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
                                        <span v-if="pickOf(player)" class="text-xs ml-1 px-1.5 py-0.5 rounded bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300">conseillé : {{ pickOf(player) === 'over' ? 'plus' : 'moins' }}</span>
                                        <span v-if="player.absent" class="text-xs text-red-600 ml-1">absent ou incertain</span>
                                    </td>
                                    <td class="px-2">{{ Math.round(player.minutes) }}</td>
                                    <td class="px-2">
                                        <InputNumber :modelValue="lineOf(player)" @update:modelValue="(v) => (lines[key(player)] = v)" :min="0.5" :step="1"
                                                     :maxFractionDigits="1" locale="fr-FR" :inputClass="['w-16 text-right text-sm py-1', stakeOf(player) ? '' : 'opacity-50']" :aria-label="`Ligne de ${player.name}`" />
                                    </td>
                                    <template v-if="linesAt">
                                    <td class="px-2 whitespace-nowrap">{{ stakeOf(player) ? `${odds(stakeOf(player).over)} / ${odds(stakeOf(player).under)}` : '–' }}</td>
                                    <td class="px-2 whitespace-nowrap">{{ stakeOf(player)?.prob_over != null ? percent(stakeOf(player).prob_over) : '–' }}</td>
                                    <td class="px-2 whitespace-nowrap" :class="pickOf(player) && edgeOf(player) ? 'text-green-600 dark:text-green-400 font-semibold' : 'text-surface-500'">
                                        {{ edgeOf(player) ? `${edgeOf(player).side} ${signed(edgeOf(player).edge)}` : '–' }}
                                    </td>
                                    </template>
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
                                    <td colspan="12" class="pb-3">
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
                Calculé sur {{ data.games_analysed }} matchs NBA. Rang adversaire : 1re = l'équipe contre qui les joueurs de ce poste dépassent le plus leur moyenne. La chance estimée ne tient pas compte des coéquipiers absents. Un bon historique ne garantit pas le résultat.
            </p>
            </template>
        </template>
    </div>
</template>
