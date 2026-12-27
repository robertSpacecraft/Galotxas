import api from '../../api/api';
import { refreshSpaCsrfToken } from '../../api/client';

export const clubUpdatesService = {
  getLatest: async ({ signal } = {}) => {
    const response = await api.get('/updates', { signal });

    return response.data.data;
  },

  /**
   * `until` viaja tal como lo entregó la API. Devuelve si queda alguna novedad posterior.
   * Un 419 no se repite: la sesión puede ser ya de otra cuenta. Solo se renueva el token,
   * para que funcione la confirmación de la siguiente apertura.
   */
  confirmSeen: async (until) => {
    try {
      const response = await api.post('/updates/seen', { until }, { skipCsrfRetry: true });

      return response.data.data.has_new_club_updates;
    } catch (error) {
      if (error.response?.status === 419) refreshSpaCsrfToken().catch(() => {});

      throw error;
    }
  },
};
