<script setup>
// Photos des joueurs concernés par un pari (props, combinés compris).
import { ref } from "vue";
import Tooltip from "primevue/tooltip";

const vTooltip = Tooltip;

defineProps({ players: { type: Array, default: () => [] } });

const apiBaseUrl = import.meta.env.VITE_API_BASE_URL;
const broken = ref(new Set());
const initials = (name) =>
  name
    .split(" ")
    .map((word) => word.charAt(0))
    .slice(0, 2)
    .join("");
</script>

<template>
  <div v-if="players.length" class="flex shrink-0 -space-x-2">
    <div
      v-for="player in players"
      :key="player.name"
      v-tooltip.top="player.name"
      class="w-9 h-9 rounded-full overflow-hidden border-2 border-surface-0 dark:border-surface-900 bg-surface-200 dark:bg-surface-700 flex items-center justify-center text-xs font-bold text-surface-600 dark:text-surface-300"
    >
      <img
        v-if="player.img && !broken.has(player.img)"
        :src="`${apiBaseUrl}/storage/${player.img}`"
        :alt="player.name"
        loading="lazy"
        class="w-full h-full object-cover"
        @error="broken.add(player.img)"
      />
      <span v-else>{{ initials(player.name) }}</span>
    </div>
  </div>
</template>
