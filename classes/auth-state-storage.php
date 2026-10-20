<?php
/**
 * MIT License
 *
 * Copyright (c) 2026 OnPay.io
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 */

/**
 * Persists the short-lived OAuth CSRF `state` and PKCE `code_verifier` across
 * the redirect from OnPay's authorize URL back to the plugin's callback.
 *
 * Uses WordPress options with a 15-minute expiry stored alongside the value.
 */
class wc_onpay_auth_state_storage implements \OnPay\AuthStateStorageInterface {
    const TTL_SECONDS = 900; // 15 minutes; the OAuth code exchange has to happen in this window.
    const STATE_KEY = 'onpay_oauth_state';
    const VERIFIER_KEY = 'onpay_oauth_verifier';

    public function saveState(string $state): void {
        $this->set(self::STATE_KEY, $state);
    }

    public function getState(): ?string {
        return $this->get(self::STATE_KEY);
    }

    public function saveCodeVerifier(string $codeVerifier): void {
        $this->set(self::VERIFIER_KEY, $codeVerifier);
    }

    public function getCodeVerifier(): ?string {
        return $this->get(self::VERIFIER_KEY);
    }

    public function clear(): void {
        delete_option(self::STATE_KEY);
        delete_option(self::VERIFIER_KEY);
    }

    private function set(string $key, string $value): void {
        update_option($key, ['value' => $value, 'expires' => time() + self::TTL_SECONDS], false);
    }

    private function get(string $key): ?string {
        $data = get_option($key);
        if (!is_array($data) || ($data['expires'] ?? 0) <= time()) {
            return null;
        }
        return is_string($data['value'] ?? null) && '' !== $data['value'] ? $data['value'] : null;
    }
}
