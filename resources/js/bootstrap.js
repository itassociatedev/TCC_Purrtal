import axios from 'axios';
import { watchConnection } from './Utils/connection.mjs';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
watchConnection(axios, () => window.dispatchEvent(new Event('signed-out')));
