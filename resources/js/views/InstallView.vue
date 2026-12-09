<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useVuelidate } from '@vuelidate/core';
import { mdiFileKeyOutline, mdiWeb } from '@mdi/js';
import { useSessionStore } from '@/stores/session.js';
import { useNotificationsStore } from '@/stores/notifications.js';
import { useServerErrors } from '@/composables/useServerErrors.js';
import { describeError } from '@/utils/errors.js';
import { fieldErrors, httpsUrl, plainApiKey, required } from '@/utils/validators.js';
import { homeFor } from '@/router/guards.js';
import ApiKeyField from '@/components/ApiKeyField.vue';
import ApiKeyHelp from '@/components/ApiKeyHelp.vue';
import TimeZoneField from '@/components/TimeZoneField.vue';

const { t } = useI18n();
const router = useRouter();
const session = useSessionStore();
const notifications = useNotificationsStore();

const form = reactive({ install_code: '', dolibarr_url: '', timezone: null, api_key: '' });
const server = useServerErrors(form);
const v$ = useVuelidate(
    {
        install_code: { required },
        dolibarr_url: { required, httpsUrl },
        timezone: { required },
        api_key: { required, plainApiKey },
    },
    form,
    { $externalResults: server.errors },
);

const submitting = ref(false);
const failure = ref(null);

async function submit() {
    failure.value = null;
    server.clear();
    if (!(await v$.value.$validate())) {
        return;
    }

    submitting.value = true;
    try {
        await session.install({
            install_code: form.install_code.trim(),
            dolibarr_url: form.dolibarr_url.trim(),
            timezone: form.timezone,
            api_key: form.api_key.trim(),
        });
        notifications.notify(t('install.done'));
        await router.replace(session.user ? homeFor(session.user) : { name: 'login' });
    } catch (error) {
        if (error.status === 409) {
            session.markInstalled();
            notifications.notify(t('install.alreadyInstalled'), 'info');
            await router.replace({ name: 'login' });
        } else if (error.isValidation) {
            server.apply(error.errors);
        } else if (error.status === 403) {
            failure.value = t('install.notAdmin');
        } else if (error.status === 429) {
            failure.value = error.retryAfter
                ? t('login.tooMany', { seconds: error.retryAfter })
                : t('login.tooManyNoDelay');
        } else {
            failure.value = describeError(error);
        }
    } finally {
        submitting.value = false;
    }
}
</script>

<template>
    <div class="app-guest-panel">
        <v-card class="pa-6 pa-sm-8" border flat>
            <h1 class="text-headline-small font-weight-semibold mb-2">{{ t('install.title') }}</h1>
            <p class="app-muted mb-6">{{ t('install.intro') }}</p>

            <v-form novalidate @submit.prevent="submit">
                <v-text-field
                    v-model="form.install_code"
                    :label="t('install.code')"
                    :hint="t('install.codeHint')"
                    persistent-hint
                    placeholder="XXXX-XXXX-XXXX-XXXX"
                    autocomplete="off"
                    autocapitalize="characters"
                    spellcheck="false"
                    :prepend-inner-icon="mdiFileKeyOutline"
                    :error-messages="fieldErrors(v$.install_code)"
                    class="mb-4 app-mono"
                    autofocus
                    @blur="v$.install_code.$touch()"
                />
                <v-text-field
                    v-model="form.dolibarr_url"
                    :label="t('install.url')"
                    :hint="t('install.urlHint')"
                    persistent-hint
                    type="url"
                    inputmode="url"
                    autocomplete="url"
                    :prepend-inner-icon="mdiWeb"
                    :error-messages="fieldErrors(v$.dolibarr_url)"
                    class="mb-4"
                    @blur="v$.dolibarr_url.$touch()"
                />
                <TimeZoneField
                    v-model="form.timezone"
                    prefill
                    :error-messages="fieldErrors(v$.timezone)"
                    class="mb-4"
                    @blur="v$.timezone.$touch()"
                />
                <ApiKeyField
                    v-model="form.api_key"
                    :label="t('install.apiKey')"
                    :error-messages="fieldErrors(v$.api_key)"
                    @blur="v$.api_key.$touch()"
                />

                <v-alert
                    v-if="failure"
                    type="error"
                    variant="tonal"
                    density="compact"
                    class="mt-2 mb-2"
                >
                    {{ failure }}
                </v-alert>

                <v-btn
                    type="submit"
                    color="primary"
                    size="large"
                    block
                    flat
                    class="mt-4"
                    :loading="submitting"
                >
                    {{ t('install.submit') }}
                </v-btn>
            </v-form>
        </v-card>

        <ApiKeyHelp class="mt-4" />
    </div>
</template>
