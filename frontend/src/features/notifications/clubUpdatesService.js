import api from '../../api/api';

export const clubUpdatesService = {
  getLatest: async ({ signal } = {}) => {
    const response = await api.get('/updates', { signal });

    return response.data.data;
  },

  // `until` viaja tal como lo entregó la API. Devuelve si queda alguna novedad posterior.
  confirmSeen: async (until) => {
    const response = await api.post('/updates/seen', { until });

    return response.data.data.has_new_club_updates;
  },
};
