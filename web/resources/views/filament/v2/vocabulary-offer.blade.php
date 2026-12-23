
        {{-- After an edit (v2.0, the apps' VocabularyOfferV2): the names and numbers the edit brought in, each a button that adds it to the vocabulary. --}}
        <div class="el-learn" role="group" aria-label="{{ __('Add to the vocabulary') }}" x-show="vocab.length" x-cloak data-vocab-offer>
            <span dir="auto" x-text="vocabProject ? @js(__("Add to :project's vocabulary so the engine gets it right next time:", ['project' => '__P__'])).replace('__P__', vocabProject) : @js(__('Add to the vocabulary so the engine gets it right next time:'))"></span>
            <template x-for="term in vocab" :key="'vocab' + term">
                <button type="button" class="el-btn" x-on:click="addTerm(term)" x-bind:aria-label="@js(__('Add :term to the vocabulary', ['term' => '__T__'])).replace('__T__', term)"><x-el.v2.icon name="plus" /><span dir="auto" x-text="term"></span></button>
            </template>
            <button type="button" class="el-btn el-btn-text" x-on:click="vocab = []">{{ __('Not now') }}</button>
        </div>
