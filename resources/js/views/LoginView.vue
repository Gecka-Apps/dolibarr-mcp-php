<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { onBeforeUnmount, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useVuelidate } from '@vuelidate/core';
import { useSessionStore } from '@/stores/session.js';
import { useServerErrors } from '@/composables/useServerErrors.js';
import { describeError } from '@/utils/errors.js';
import { fieldErrors, plainApiKey, required } from '@/utils/validators.js';
import { navigation } from '@/utils/navigation.js';
import { homeFor, safeRedirect } from '@/router/guards.js';
import ApiKeyField from '@/components/ApiKeyField.vue';
import ApiKeyHelp from '@/components/ApiKeyHelp.vue';

const { t } = useI18n();
const route = useRoute();
const router = useRouter();
const session = useSessionStore();

const form = reactive({ api_key: '' });
const server = useServerErrors(form);
const v$ = useVuelidate({ api_key: { required, plainApiKey } }, form, {
    $externalResults: server.errors,
});

const submitting = ref(false);
// { type: 'warning' | 'error', key, params } rendered as an alert above the button.
const failure = ref(null);
const lockedUntil = ref(0);
const now = ref(Date.now());
let ticker = null;

function startCooldown(seconds) {
    lockedUntil.value = Date.now() + seconds * 1000;
    clearInterval(ticker);
    ticker = setInterval(() => {
        now.value = Date.now();
        if (now.value >= lockedUntil.value) {
            clearInterval(ticker);
            failure.value = null;
        }
    }, 1000);
}

function remainingSeconds() {
    return Math.max(0, Math.ceil((lockedUntil.value - now.value) / 1000));
}

onBeforeUnmount(() => clearInterval(ticker));

async function submit() {
    failure.value = null;
    server.clear();
    if (!(await v$.value.$validate())) {
        return;
    }

    submitting.value = true;
    try {
        await session.login(form.api_key.trim());
        const target = safeRedirect(route.query.redirect);
        // A path no page of the interface answers, such as an OAuth
        // authorization request, belongs to the server.
        if (target && !router.resolve(target).name) {
            navigation.assign(target);
            return;
        }
        await router.replace(target ?? homeFor(session.user));
    } catch (error) {
        if (error.status === 422) {
            server.apply({ api_key: [t('login.rejected')] });
        } else if (error.status === 403) {
            failure.value = { type: 'warning', key: 'login.notGranted' };
        } else if (error.status === 503) {
            failure.value = {
                type: 'error',
                text: error.serverMessage ?? undefined,
                key: 'login.dolibarrUnreachable',
            };
        } else if (error.status === 429) {
            if (error.retryAfter) {
                now.value = Date.now();
                startCooldown(error.retryAfter);
                failure.value = { type: 'warning', key: 'login.tooMany' };
            } else {
                failure.value = { type: 'warning', key: 'login.tooManyNoDelay' };
            }
        } else {
            failure.value = { type: 'error', text: describeError(error) };
        }
    } finally {
        submitting.value = false;
    }
}
</script>

<template>
    <div class="app-guest-panel">
        <v-card class="pa-6 pa-sm-8" border flat>
            <h1 class="text-headline-small font-weight-semibold mb-2">{{ t('login.title') }}</h1>
            <p class="app-muted mb-6">{{ t('login.intro') }}</p>

            <v-form novalidate @submit.prevent="submit">
                <ApiKeyField
                    v-model="form.api_key"
                    :label="t('login.apiKey')"
                    :error-messages="fieldErrors(v$.api_key)"
                    autofocus
                    @blur="v$.api_key.$touch()"
                />

                <v-alert
                    v-if="failure"
                    :type="failure.type"
                    variant="tonal"
                    density="compact"
                    class="mt-2"
                >
                    {{ failure.text ?? t(failure.key, { seconds: remainingSeconds() }) }}
                </v-alert>

                <v-btn
                    type="submit"
                    color="primary"
                    size="large"
                    block
                    flat
                    class="mt-4"
                    :loading="submitting"
                    :disabled="remainingSeconds() > 0"
                >
                    {{ t('login.submit') }}
                </v-btn>
            </v-form>
        </v-card>

        <ApiKeyHelp class="mt-4" />
    </div>
</template>
