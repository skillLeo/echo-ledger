
        {{-- Madad (md_people), in the place of vocabulary-offer: the names an edit brought in, each a button that puts it among the person's own words, so the next call hears it right. The name is kept apart from the sentence, so an English one does not turn an Urdu sentence round. --}}
        <div class="el-learn" role="group" aria-label="{{ __('Remember for next time') }}" x-show="vocab.length" x-cloak data-vocab-offer>
            <span dir="auto" x-text="vocabProject ? @js(__('Remember for :project:', ['project' => '__P__'])).replace('__P__', () => '\u2068' + vocabProject + '\u2069') : @js(__('Remember for next time:'))"></span>
            <template x-for="term in vocab" :key="'vocab' + term">
                <button type="button" class="el-btn" x-on:click="addTerm(term)" x-bind:aria-label="(vocabProject ? @js(__('Remember “:term” for :project', ['term' => '__T__', 'project' => '__P__'])).replace('__P__', () => vocabProject) : @js(__('Remember “:term”', ['term' => '__T__']))).replace('__T__', () => term)"><x-el.v2.icon name="plus" /><span dir="auto" x-text="term"></span></button>
            </template>
            <button type="button" class="el-btn el-btn-text" x-on:click="vocab = []">{{ __('Not now') }}</button>
        </div>
