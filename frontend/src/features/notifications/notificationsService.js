import api from '../../api/api';

const BASE_PATH = '/me/notifications';

export const notificationsService = {
  getPage: async (page, { signal } = {}) => {
    const response = await api.get(BASE_PATH, { params: { page }, signal });

    return { items: response.data.data, meta: response.data.meta };
  },

  // Avisos personales sin leer y si hay novedades generales sin consultar.
  getIndicators: async () => {
    const response = await api.get(`${BASE_PATH}/unread-count`);
    const { unread_count: unreadCount, has_new_club_updates: hasNewClubUpdates } = response.data.data;

    return { unreadCount, hasNewClubUpdates: hasNewClubUpdates === true };
  },

  markAsRead: async (id) => {
    const response = await api.patch(`${BASE_PATH}/${encodeURIComponent(id)}/read`);

    return response.data.data;
  },

  // `until` viaja tal como lo entregó la API: `Date` perdería los microsegundos.
  markAllAsRead: async (until) => {
    const response = await api.post(`${BASE_PATH}/read-all`, { until });

    return response.data.data.unread_count;
  },
};
