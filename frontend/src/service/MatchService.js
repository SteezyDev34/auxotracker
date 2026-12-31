import ApiService from './ApiService';

const MatchService = {
    async getTodayMatches(sportId = null, date = null, page = 1, perPage = 50, sort = null, valueBetsOnly = false) {
        const params = { page, per_page: perPage };
        if (sportId) params.sport_id = sportId;
        if (date) params.date = date;
        if (sort) params.sort = sort;
        if (valueBetsOnly) params.value_bets = 1;
        return ApiService.get('/matches/today', { params });
    },

    async getNbaProps(eventId) {
        return ApiService.get(`/matches/${eventId}/nba-props`);
    },

    /** Demande au Mac de lire les cotes Stake maintenant (force : même si elles sont récentes). */
    async requestNbaOdds(eventId, force = false) {
        return ApiService.post(`/matches/${eventId}/nba-odds`, { force });
    },

    async getNbaOddsStatus(eventId) {
        return ApiService.get(`/matches/${eventId}/nba-odds`);
    },

    async getNbaPicks(date) {
        return ApiService.get('/nba/picks', { params: { date } });
    }
};

export default MatchService;
