<dialog class="modal review-modal" id="deleteUserModal{{ $account->Id }}"
        aria-labelledby="deleteUserTitle{{ $account->Id }}"
        aria-describedby="deleteUserDescription{{ $account->Id }}">
    <header class="modal-header">
        <h2 id="deleteUserTitle{{ $account->Id }}">Hapus Pengguna</h2>
        <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
    </header>

    <form class="review-modal-stack" method="POST"
          action="{{ route('users.destroy', ['account' => $account] + $listQuery) }}" data-user-submit>
        @csrf
        @method('DELETE')
        <div class="modal-body review-modal-body">
            <p id="deleteUserDescription{{ $account->Id }}">
                Apakah Anda yakin ingin menghapus akun <strong>{{ $account->User }}</strong>?
            </p>
            <p class="form-note">Akun tidak dapat masuk kembali. Riwayat aktivitas dan data pengguna tetap tersimpan.</p>
        </div>
        <footer class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
            <button type="submit" class="btn btn-danger">Hapus</button>
        </footer>
    </form>
</dialog>
