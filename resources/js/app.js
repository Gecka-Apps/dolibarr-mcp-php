// SPDX-License-Identifier: AGPL-3.0-or-later

import { createApp } from 'vue';
import { createPinia } from 'pinia';
import App from './App.vue';
import { i18n } from './i18n/index.js';
import { createAppRouter } from './router/index.js';
import { createAppVuetify } from './plugins/vuetify.js';
import './styles/app.css';

const app = createApp(App);

app.use(createPinia());
app.use(i18n);
app.use(createAppVuetify());
app.use(createAppRouter());

app.mount('#app');
