/**
 * Automat: reels from Instagram sent on to YouTube and TikTok.
 */
import api from './api';

export const crosspostService = {
    async get() {
        return await api.get('/crosspost/index.php');
    },

    /** { enabled?, youtube?, tiktok? } */
    async save(settings) {
        return await api.post('/crosspost/index.php', settings);
    },

    /** Look for new reels and send the waiting ones now. */
    async run() {
        return await api.post('/crosspost/run.php');
    },

    async retry(id, target) {
        return await api.post('/crosspost/retry.php', { id, target });
    },
};

export default crosspostService;
