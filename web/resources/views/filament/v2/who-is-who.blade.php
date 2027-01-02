

        {{-- "Who is who?" (App\Services\VoiceNames): voices that nobody has named, when another version of the text took the place of the one with the names, and it can count them the other way round, or when the project knows names. One press names a voice; the others say "Speaker 1" meanwhile. --}}
        <style>
            .el-player .el-voices { display: grid; gap: var(--el-space-12); padding: var(--el-space-12) var(--el-space-16); border-radius: var(--el-radius-lg); background: var(--el-active); font-size: var(--el-text-body-size); }
            .el-player .el-voices p { margin: 0; }
            .el-player .el-voices strong { font-weight: 600; }
            .el-player .el-voice { display: grid; gap: var(--el-space-4); }
            /* What a voice says: as a line of the text looks, in the letters of its language. */
            .el-player .el-voice-says { display: block; width: 100%; margin: 0; padding: var(--el-space-2) 0; border: 0; border-radius: var(--el-radius-sm); background: transparent; color: inherit; font: inherit; text-align: start; overflow-wrap: anywhere; cursor: pointer; }
            .el-player .el-voice-says:hover { background: var(--el-hover); }
            .el-player .el-voice-says[lang="ur"] { font-family: var(--el-text-urdu-transcript-font); font-size: var(--el-text-urdu-transcript-size); line-height: var(--el-text-urdu-transcript-line); }
            .el-player .el-voice-says[lang="ar"] { font-family: var(--el-text-arabic-transcript-font); font-size: var(--el-text-arabic-transcript-size); line-height: var(--el-text-arabic-transcript-line); }
            .el-player .el-voice-names { display: flex; flex-wrap: wrap; gap: var(--el-space-8); }
            .el-player .el-voices .el-btn:not(.el-btn-text, :hover) { background: var(--el-bg); }
        </style>
        <template x-if="d.who">
            <section class="el-voices" aria-labelledby="el-voices-title" data-who-is-who>
                <p><strong id="el-voices-title">{{ __('Who is who?') }}</strong><br>
                    <span x-show="! d.who.first">{{ __('This is another version of the text, and it may count the voices in another order. Choose the name for each voice.') }}</span>
                    <span x-show="d.who.first">{{ __('These names are remembered for this project. Choose the name for each voice.') }}</span></p>
                <template x-for="v in d.who.voices" :key="'who' + v.label">
                    <div class="el-voice" role="group" :aria-label="v.label">
                        <span><strong x-text="v.label"></strong> <span class="el-time" x-text="clock(v.at_ms)"></span></span>
                        <button type="button" class="el-voice-says" dir="auto" :lang="d.language_code" x-on:click="seekTo(v.at_ms)" x-text="'“' + v.text + '”'"></button>
                        <span class="el-voice-names">
                            <template x-for="name in d.who.names" :key="name"><button type="button" class="el-btn" :disabled="naming" x-on:click="nameVoice(v.label, name)"><bdi x-text="name"></bdi></button></template>
                        </span>
                    </div>
                </template>
                <span class="el-voice-names">
                    <button type="button" class="el-btn el-btn-text" x-on:click="$wire.mountAction('speakers')">{{ __('Rename speakers') }}</button>
                    <button type="button" class="el-btn el-btn-text" :disabled="naming" x-on:click="nameVoice(null, null)">{{ __('Not sure') }}</button>
                </span>
            </section>
        </template>
