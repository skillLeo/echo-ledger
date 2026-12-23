{{--
    The file picker (FilePond, inside Filament's file upload: the profile photo, a recording's files) in Urdu. Filament
    brings FilePond's own words in many languages but not Urdu, so they stayed English in an Urdu console ("tap to
    cancel", "Upload complete", "590 bytes"). Each picker gets them as it starts; a placeholder Filament set (its
    first line) is kept. {filesize} and the other braces are FilePond's own, filled in by it, isolated in the line.
--}}
@php
    $value = fn (string $text): string => (string) preg_replace('/\{(\w+)\}/', "\u{2068}{\$1}\u{2069}", $text);
    $labels = [
        'labelIdle' => __('Drag & Drop your files or :browse', ['browse' => '<span class="filepond--label-action">'.e(__('Browse')).'</span>']),
        'labelInvalidField' => __('Field contains invalid files'),
        'labelFileWaitingForSize' => __('Waiting for size'),
        'labelFileSizeNotAvailable' => __('Size not available'),
        'labelFileLoading' => __('Loading'),
        'labelFileLoadError' => __('Error during load'),
        'labelFileProcessing' => __('Uploading'),
        'labelFileProcessingComplete' => __('Upload complete'),
        'labelFileProcessingAborted' => __('Upload cancelled'),
        'labelFileProcessingError' => __('Error during upload'),
        'labelFileProcessingRevertError' => __('Error during revert'),
        'labelFileRemoveError' => __('Error during remove'),
        'labelTapToCancel' => __('tap to cancel'),
        'labelTapToRetry' => __('tap to retry'),
        'labelTapToUndo' => __('tap to undo'),
        'labelButtonRemoveItem' => __('Remove'),
        'labelButtonAbortItemLoad' => __('Abort'),
        'labelButtonRetryItemLoad' => __('Retry'),
        'labelButtonAbortItemProcessing' => __('Cancel'),
        'labelButtonUndoItemProcessing' => __('Undo'),
        'labelButtonRetryItemProcessing' => __('Retry'),
        'labelButtonProcessItem' => __('Upload'),
        'labelFileSizeBytes' => __('bytes'),
        'labelMaxFileSizeExceeded' => __('File is too large'),
        'labelMaxFileSize' => $value(__('Maximum file size is {filesize}')),
        'labelMaxTotalFileSizeExceeded' => __('Maximum total size exceeded'),
        'labelMaxTotalFileSize' => $value(__('Maximum total file size is {filesize}')),
        'labelFileTypeNotAllowed' => __('File of invalid type'),
        'fileValidateTypeLabelExpectedTypes' => $value(__('Expects {allButLastType} or {lastType}')),
        'imageValidateSizeLabelFormatError' => __('Image type not supported'),
        'imageValidateSizeLabelImageSizeTooSmall' => __('Image is too small'),
        'imageValidateSizeLabelImageSizeTooBig' => __('Image is too big'),
        'imageValidateSizeLabelExpectedMinSize' => $value(__('Minimum size is {minWidth} × {minHeight}')),
        'imageValidateSizeLabelExpectedMaxSize' => $value(__('Maximum size is {maxWidth} × {maxHeight}')),
        'imageValidateSizeLabelImageResolutionTooLow' => __('Resolution is too low'),
        'imageValidateSizeLabelImageResolutionTooHigh' => __('Resolution is too high'),
        'imageValidateSizeLabelExpectedMinResolution' => $value(__('Minimum resolution is {minResolution}')),
        'imageValidateSizeLabelExpectedMaxResolution' => $value(__('Maximum resolution is {maxResolution}')),
    ];
@endphp
<script>
    (() => {
        const labels = @js($labels);
        document.addEventListener('FilePond:init', (event) => {
            const pond = event.detail && event.detail.pond;
            if (!pond || typeof pond.setOptions !== 'function') return;
            // FilePond's own first line only: a placeholder Filament set stays.
            const own = typeof pond.labelIdle !== 'string' || pond.labelIdle.includes('filepond--label-action');
            const { labelIdle, ...rest } = labels;
            pond.setOptions(own ? labels : rest);
        });
    })();
</script>
