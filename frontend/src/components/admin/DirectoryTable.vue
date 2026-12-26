<script setup>
// Liste admin commune aux vues Équipes et Joueurs : recherche dynamique,
// filtres sport / ligue (/ équipe), tri et pagination faits par l'API.
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import Button from 'primevue/button';
import Column from 'primevue/column';
import DataTable from 'primevue/datatable';
import InputText from 'primevue/inputtext';
import Select from 'primevue/select';
import AdminDirectoryService from '@/service/AdminDirectoryService';
import { SportService } from '@/service/SportService';

const props = defineProps({
    type: { type: String, required: true, validator: (v) => ['teams', 'players'].includes(v) },
});

const SEARCH_DELAY = 300;
const apiBaseUrl = import.meta.env.VITE_API_BASE_URL;
const isPlayers = computed(() => props.type === 'players');

const rows = ref([]);
const total = ref(0);
const first = ref(0);
const perPage = ref(50);
const sortField = ref('sport');
const sortOrder = ref(1);
const loading = ref(false);
const error = ref(null);

const search = ref('');
const sport = ref(null);
const league = ref(null);
const team = ref(null);
const sports = ref([]);
const leagues = ref([]);
const teams = ref([]);

const hasFilters = computed(() => !!(search.value || sport.value || league.value || team.value));

const timers = {};
function debounce(key, fn) {
    clearTimeout(timers[key]);
    timers[key] = setTimeout(fn, SEARCH_DELAY);
}
onBeforeUnmount(() => Object.values(timers).forEach(clearTimeout));

// Seule la dernière requête de chaque type compte : une réponse lente à une
// ancienne saisie ne doit pas écraser les résultats plus récents.
const requestIds = {};
async function latest(key, request) {
    const id = (requestIds[key] = (requestIds[key] || 0) + 1);
    try {
        const result = await request();
        return id === requestIds[key] ? result : null;
    } catch (e) {
        if (id !== requestIds[key]) return null;
        throw e;
    }
}

async function load() {
    clearTimeout(timers.search);
    loading.value = true;
    error.value = null;
    const params = {
        search: search.value?.trim(),
        sport_id: sport.value?.id,
        league_id: league.value?.id,
        team_id: team.value?.id,
        sort: sortField.value,
        direction: sortOrder.value === -1 ? 'desc' : 'asc',
        page: Math.floor(first.value / perPage.value) + 1,
        per_page: perPage.value,
    };
    try {
        const res = await latest('rows', () =>
            isPlayers.value ? AdminDirectoryService.getPlayers(params) : AdminDirectoryService.getTeams(params)
        );
        if (!res) return;
        rows.value = res.data;
        total.value = res.pagination.total;
    } catch (e) {
        console.error(e);
        rows.value = [];
        total.value = 0;
        error.value = 'Impossible de charger la liste.';
    }
    loading.value = false;
}

function reload() {
    first.value = 0;
    load();
}

// Garde l'élément choisi dans la liste, même s'il ne correspond plus à la recherche
function withSelected(list, selected) {
    return selected && !list.some((o) => o.id === selected.id) ? [selected, ...list] : list;
}

async function loadLeagues(text = '') {
    try {
        const res = await latest('leagues', () =>
            AdminDirectoryService.getLeagues({ sport_id: sport.value?.id, search: text.trim(), per_page: 100 })
        );
        if (!res) return;
        const options = res.data.map((l) => ({
            id: l.id,
            label: l.country?.name ? `${l.name} (${l.country.name})` : l.name,
        }));
        leagues.value = withSelected(options, league.value);
    } catch (e) {
        console.error(e);
    }
}

async function loadTeams(text = '') {
    if (!isPlayers.value) return;
    try {
        const res = await latest('teams', () =>
            AdminDirectoryService.getTeams({
                sport_id: sport.value?.id,
                league_id: league.value?.id,
                search: text.trim(),
                sort: 'team',
                per_page: 100,
            })
        );
        if (!res) return;
        const options = res.data.map((t) => ({
            id: t.id,
            label: t.league_name ? `${t.name} (${t.league_name})` : t.name,
        }));
        teams.value = withSelected(options, team.value);
    } catch (e) {
        console.error(e);
    }
}

watch(search, () => debounce('search', reload));

function onSportChange() {
    league.value = null;
    team.value = null;
    loadLeagues();
    loadTeams();
    reload();
}

function onLeagueChange() {
    team.value = null;
    loadTeams();
    reload();
}

function onSort(event) {
    sortField.value = event.sortField;
    sortOrder.value = event.sortOrder;
    reload();
}

function onPage(event) {
    first.value = event.first;
    perPage.value = event.rows;
    load();
}

function resetFilters() {
    search.value = '';
    sport.value = null;
    onSportChange();
}

function imageUrl(img, folder) {
    if (!img) return null;
    return `${apiBaseUrl}/storage/${img.includes('/') ? img : `${folder}/${img}`}`;
}

function hideImage(event) {
    event.target.style.visibility = 'hidden';
}

onMounted(async () => {
    load();
    loadLeagues();
    loadTeams();
    try {
        sports.value = await SportService.getSports();
    } catch (e) {
        console.error(e);
    }
});
</script>

<template>
    <div class="card flex flex-col gap-4">
        <div>
            <h2 class="text-2xl font-bold m-0">{{ isPlayers ? 'Joueurs' : 'Équipes' }}</h2>
            <p class="text-surface-500 dark:text-surface-400 m-0" aria-live="polite">
                {{ total.toLocaleString('fr-FR') }} {{ isPlayers ? 'joueur' : 'équipe' }}{{ total > 1 ? 's' : '' }}
            </p>
        </div>

        <div class="flex flex-wrap gap-3 items-end">
            <div class="flex flex-col gap-1 w-full sm:w-72">
                <label for="directory-search" class="text-sm text-surface-600 dark:text-surface-400">Recherche</label>
                <InputText id="directory-search" v-model="search" class="w-full" autocomplete="off"
                           :placeholder="isPlayers ? 'Nom du joueur ou de l\'équipe' : 'Nom de l\'équipe'" />
            </div>
            <div class="flex flex-col gap-1 w-full sm:w-48">
                <label for="directory-sport" class="text-sm text-surface-600 dark:text-surface-400">Sport</label>
                <Select v-model="sport" :options="sports" optionLabel="name" dataKey="id" inputId="directory-sport"
                        placeholder="Tous les sports" showClear class="w-full" @change="onSportChange" />
            </div>
            <div class="flex flex-col gap-1 w-full sm:w-64">
                <label for="directory-league" class="text-sm text-surface-600 dark:text-surface-400">Ligue</label>
                <Select v-model="league" :options="leagues" optionLabel="label" dataKey="id" inputId="directory-league"
                        placeholder="Toutes les ligues" showClear filter autoFilterFocus filterPlaceholder="Chercher une ligue"
                        emptyFilterMessage="Aucune ligue trouvée" emptyMessage="Aucune ligue" class="w-full"
                        @filter="(e) => debounce('leagues', () => loadLeagues(e.value))" @change="onLeagueChange" />
            </div>
            <div v-if="isPlayers" class="flex flex-col gap-1 w-full sm:w-64">
                <label for="directory-team" class="text-sm text-surface-600 dark:text-surface-400">Équipe</label>
                <Select v-model="team" :options="teams" optionLabel="label" dataKey="id" inputId="directory-team"
                        placeholder="Toutes les équipes" showClear filter autoFilterFocus filterPlaceholder="Chercher une équipe"
                        emptyFilterMessage="Aucune équipe trouvée" emptyMessage="Aucune équipe" class="w-full"
                        @filter="(e) => debounce('teams', () => loadTeams(e.value))" @change="reload" />
            </div>
            <Button v-if="hasFilters" label="Réinitialiser" icon="pi pi-times" text @click="resetFilters" />
        </div>

        <div v-if="error" class="text-red-500 text-center py-8">{{ error }}</div>

        <DataTable v-else :value="rows" dataKey="id" lazy paginator :first="first" :rows="perPage"
                   :rowsPerPageOptions="[25, 50, 100, 200]" :totalRecords="total" :loading="loading"
                   :sortField="sortField" :sortOrder="sortOrder" size="small" stripedRows
                   @page="onPage" @sort="onSort">
            <template #empty>
                <div class="text-center py-8 text-surface-500">
                    {{ loading ? 'Chargement…' : 'Aucun résultat pour ces filtres.' }}
                </div>
            </template>

            <Column v-if="isPlayers" field="name" header="Joueur" sortable sortField="player">
                <template #body="{ data }">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-full bg-surface-100 dark:bg-surface-800 shrink-0 overflow-hidden">
                            <img v-if="data.img" :key="data.id" :src="imageUrl(data.img, 'player_images')" alt=""
                                 loading="lazy" class="w-full h-full object-cover" @error="hideImage" />
                            <span v-else class="w-full h-full flex items-center justify-center">
                                <i class="pi pi-user text-surface-400"></i>
                            </span>
                        </div>
                        <span class="font-medium">{{ data.name }}</span>
                    </div>
                </template>
            </Column>
            <Column v-if="isPlayers" field="position" header="Poste">
                <template #body="{ data }">{{ data.position || '–' }}</template>
            </Column>

            <Column header="Équipe" sortable sortField="team">
                <template #body="{ data }">
                    <div class="flex items-center gap-2">
                        <span class="w-7 h-7 shrink-0">
                            <img v-if="isPlayers ? data.team_img : data.img" :key="data.id" alt="" loading="lazy"
                                 :src="imageUrl(isPlayers ? data.team_img : data.img, 'team_logos')"
                                 class="w-full h-full object-contain" @error="hideImage" />
                        </span>
                        <span :class="{ 'font-medium': !isPlayers }">{{ isPlayers ? data.team_name || 'Sans équipe' : data.name }}</span>
                    </div>
                </template>
            </Column>
            <Column header="Ligue" sortable sortField="league">
                <template #body="{ data }">
                    <template v-if="data.league_name">
                        {{ data.league_name }}
                        <div v-if="data.country_name" class="text-xs text-surface-500">{{ data.country_name }}</div>
                    </template>
                    <template v-else>–</template>
                </template>
            </Column>
            <Column header="Sport" sortable sortField="sport">
                <template #body="{ data }">{{ data.sport_name || '–' }}</template>
            </Column>
            <Column v-if="!isPlayers" field="players_count" header="Joueurs" />
        </DataTable>
    </div>
</template>
