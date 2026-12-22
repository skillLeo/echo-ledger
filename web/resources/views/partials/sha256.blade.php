{{-- SHA-256 fed slice by slice, shared by the console's Upload and the public request page (/r/…): the browser's own
     (SubtleCrypto) needs the whole file in memory, and plain-http pages do not have it at all. --}}
{{-- The public request page's policy runs inline scripts with its nonce only; the console has none. --}}
<script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
    window.ElSha256 = window.ElSha256 || (() => {
        const K = new Uint32Array([
            0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
            0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
            0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
            0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
            0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
            0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
            0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
            0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
        ]);

        return class Sha256 {
            constructor() {
                this.h = new Uint32Array([0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19]);
                this.w = new Uint32Array(64);
                this.buffer = new Uint8Array(64);
                this.buffered = 0;
                this.length = 0;
            }

            update(data) {
                let i = 0;
                this.length += data.length;
                if (this.buffered > 0) {
                    i = Math.min(64 - this.buffered, data.length);
                    this.buffer.set(data.subarray(0, i), this.buffered);
                    this.buffered += i;
                    if (this.buffered < 64) return this;
                    this.block(this.buffer, 0);
                    this.buffered = 0;
                }
                for (; i + 64 <= data.length; i += 64) this.block(data, i);
                if (i < data.length) {
                    this.buffer.set(data.subarray(i), 0);
                    this.buffered = data.length - i;
                }
                return this;
            }

            block(d, o) {
                const w = this.w, h = this.h;
                for (let i = 0; i < 16; i++, o += 4) w[i] = (d[o] << 24) | (d[o + 1] << 16) | (d[o + 2] << 8) | d[o + 3];
                for (let i = 16; i < 64; i++) {
                    const x = w[i - 15], y = w[i - 2];
                    const s0 = ((x >>> 7) | (x << 25)) ^ ((x >>> 18) | (x << 14)) ^ (x >>> 3);
                    const s1 = ((y >>> 17) | (y << 15)) ^ ((y >>> 19) | (y << 13)) ^ (y >>> 10);
                    w[i] = (w[i - 16] + s0 + w[i - 7] + s1) | 0;
                }
                let a = h[0], b = h[1], c = h[2], dd = h[3], e = h[4], f = h[5], g = h[6], hh = h[7];
                for (let i = 0; i < 64; i++) {
                    const s1 = ((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7));
                    const t1 = (hh + s1 + ((e & f) ^ (~e & g)) + K[i] + w[i]) | 0;
                    const s0 = ((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10));
                    const t2 = (s0 + ((a & b) ^ (a & c) ^ (b & c))) | 0;
                    hh = g; g = f; f = e; e = (dd + t1) | 0; dd = c; c = b; b = a; a = (t1 + t2) | 0;
                }
                h[0] += a; h[1] += b; h[2] += c; h[3] += dd; h[4] += e; h[5] += f; h[6] += g; h[7] += hh;
            }

            hex() {
                const bits = this.length * 8;
                const pad = new Uint8Array((this.buffered < 56 ? 56 : 120) - this.buffered + 8);
                const high = Math.floor(bits / 0x100000000), low = bits >>> 0, n = pad.length;
                pad[0] = 0x80;
                for (let i = 0; i < 4; i++) {
                    pad[n - 8 + i] = (high >>> (24 - 8 * i)) & 255;
                    pad[n - 4 + i] = (low >>> (24 - 8 * i)) & 255;
                }
                this.update(pad);
                return Array.from(this.h, (v) => v.toString(16).padStart(8, '0')).join('');
            }
        };
    })();
</script>
