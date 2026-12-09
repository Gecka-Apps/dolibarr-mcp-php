// SPDX-License-Identifier: AGPL-3.0-or-later

// Full page loads, for pages the server renders itself. Kept on an object so
// tests can replace the call: jsdom does not let window.location be stubbed.
export const navigation = {
    assign(url) {
        window.location.assign(url);
    },
    reload() {
        window.location.reload();
    },
};
