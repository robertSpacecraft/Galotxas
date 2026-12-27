import api from '../../api/api';

export const clubUpdatesService = {
  getLatest: async ({ signal } = {}) => {
    const response = await api.get('/updates', { signal });

    return response.data.data;
  },
};
