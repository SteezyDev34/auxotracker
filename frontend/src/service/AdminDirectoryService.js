import ApiService from './ApiService';

/** Annuaire admin des équipes, joueurs et ligues (routes /admin, lecture seule). */
const AdminDirectoryService = {
    getTeams: (params) => ApiService.get('/admin/teams', { params }),
    getPlayers: (params) => ApiService.get('/admin/players', { params }),
    getLeagues: (params) => ApiService.get('/admin/leagues', { params }),
};

export default AdminDirectoryService;
