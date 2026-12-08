@extends('layouts.app')

@section('title', 'Master CV')

@section('content')
<div class="page-stack" id="masterCvPage">
    <p class="customer-alert customer-alert-success" data-cv-notice role="status" tabindex="-1" hidden></p>
    <div class="page-stack" data-cv-list>
        @include('master-cv.listing')
    </div>
    @if ($canManage)
        @include('master-cv.form-modal')
    @endif
    @if ($canImport)
        @include('master-cv.import-modal')
    @endif
    @if ($canManage || $canImport)
        <dialog class="modal cv-review-modal" id="cvReviewModal" aria-labelledby="cvReviewTitle">
            <header class="modal-header">
                <h2 id="cvReviewTitle" tabindex="-1">Konfirmasi Perubahan</h2>
                <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
            </header>
            <div class="cv-review-content" data-cv-review-content></div>
        </dialog>
    @endif
</div>
@endsection

