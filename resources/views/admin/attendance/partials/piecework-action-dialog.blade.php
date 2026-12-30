<dialog class="piecework-action-dialog" data-piecework-action-dialog aria-labelledby="piecework-action-title">
    <form method="POST" class="piecework-action-form" data-piecework-action-form>
        @csrf
        <input type="hidden" name="_method" value="" data-piecework-method disabled>
        <h2 id="piecework-action-title" data-piecework-action-title></h2>
        <p data-piecework-action-product></p>
        <label>
            <span data-piecework-quantity-label>Jumlah barang</span>
            <input type="number" name="quantity" min="1" required data-piecework-action-quantity>
        </label>
        <button type="button" class="btn" data-piecework-fill-all>Semua</button>
        <label data-piecework-cancellation-reason-field hidden>
            <span>Alasan pembatalan</span>
            <select name="cancellation_reason" required disabled data-piecework-cancellation-reason>
                <option value="">Pilih alasan</option>
                <option value="kesalahan_input">Kesalahan input (tidak dihitung sebagai masalah)</option>
                <optgroup label="Pembatalan">
                    <option value="tidak_hadir">Tidak hadir</option>
                    <option value="pengerjaan_lama">Pengerjaan lama</option>
                </optgroup>
            </select>
        </label>
        <label data-piecework-quality-field>
            <span>Kualitas hasil</span>
            <select name="quality_result" required data-piecework-quality>
                <option value="">Pilih kualitas hasil</option>
                <option value="Bagus">Bagus</option>
                <option value="Kurang">Kurang</option>
            </select>
        </label>
        <label>
            <span data-piecework-note-label>Catatan (opsional)</span>
            <textarea name="note" rows="3" maxlength="1000" data-piecework-action-note></textarea>
        </label>
        <div class="piecework-action-actions">
            <button type="button" class="btn" data-piecework-action-close>Batal</button>
            <button type="submit" class="btn primary" data-piecework-action-submit></button>
        </div>
    </form>
</dialog>
