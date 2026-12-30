@extends('layouts.admin')

@section('title', 'Ubah Order')

@section('content')
@php
    $guestSourceOptions = ['Gmaps', 'Instagram', 'Website', 'Lokal'];
    $currentGuestSource = old('guest_source', $order->guest_source ?? '');
    $isCustomGuestSource = $currentGuestSource === '__custom' || ($currentGuestSource !== '' && ! in_array($currentGuestSource, $guestSourceOptions, true));
    $customGuestSource = old('guest_source_custom', $isCustomGuestSource && $currentGuestSource !== '__custom' ? $currentGuestSource : '');
    $productPhotoCount = $order->items
        ->filter(fn ($item) => $item->source !== 'Stock')
        ->sum(fn ($item) => count($item->status_evidence_images));
@endphp

<div class="container order-edit-page">

    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Penjualan</p>
            <h1>Ubah SPK {{ $order->order_id }}</h1>
            <p>Perbarui informasi pelanggan dan produk pesanan.</p>
        </div>
        <div class="page-heading-actions">
            @if($canRequestOrderCancellation)
                <form
                    action="{{ route('orders.cancellations.store', $order) }}"
                    method="POST"
                    onsubmit="return confirm('Ajukan pembatalan seluruh order ini ke PF? Nilai order akan dikurangi setelah disetujui.')"
                >
                    @csrf
                    <button type="submit" class="btn">Ajukan cancel seluruh order</button>
                </form>
            @endif
            @if($hasPendingOrderCancellation)
                <p class="muted" role="status">Permintaan cancel order sedang menunggu keputusan PF.</p>
            @endif
            <a class="btn" href="{{ route('orders.show', $order) }}">Kembali ke detail</a>
        </div>
    </div>


    <div
        id="order-form-errors"
        class="field-error"
        role="alert"
        aria-live="assertive"
        @if(!$errors->any()) hidden @endif
    >
        <ul>
            @foreach($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>


    <form
        class="order-create-form"
        action="{{ route('orders.update', $order) }}"
        method="POST"
        enctype="multipart/form-data"
        data-ajax-validation
        data-validation-errors="order-form-errors"
        data-order-paid-percentage="{{ $order->paid_percentage }}"
    >

        @csrf
        @method('PUT')


        {{-- ORDER --}}

        <div class="card order-form-section">

            <h2>Informasi Order</h2>

            <div class="row order-form-grid">

                <div class="form-group">

                    <label>SPK</label>

                    <input
                        type="text"
                        name="order_id"
                        value="{{ old('order_id', $order->order_id) }}"
                        required
                    >

                </div>


                <div class="form-group">

                    <label>Tamu</label>

                    <div class="guest-wrapper">
                        <input
                            type="text"
                            name="guest_picker"
                            list="guest-options"
                            value="{{ old('guest_name', $order->guest_name) }}"
                            placeholder="Pilih tamu atau ketik nama baru"
                            autocomplete="off"
                            oninput="updateGuestPhone(this)"
                            required
                        >
                        <input type="hidden" name="guest_id" value="{{ old('guest_id', $order->guest_id) }}">
                        <input
                            type="hidden"
                            name="guest_name"
                            value="{{ old('guest_name', $order->guest_name) }}"
                        >
                        @if(auth()->user()->canAccessMenu('guests'))
                            <button
                                type="button"
                                class="btn btn-success"
                                onclick="openGuestModal(this)"
                                aria-label="Tambah tamu"
                            >
                                +
                            </button>
                        @endif
                    </div>
                    <small>Pilih tamu dari daftar atau ketik nama baru untuk mendaftarkannya.</small>

                </div>


                <div class="form-group">

                    <label for="guest-source-select">Sumber Tamu</label>
                    <select id="guest-source-select" name="guest_source" onchange="updateGuestSource()" required>
                        <option value="">-- Pilih sumber --</option>
                        @foreach($guestSourceOptions as $guestSource)
                            <option value="{{ $guestSource }}" @selected($currentGuestSource === $guestSource)>
                                {{ $guestSource }}
                            </option>
                        @endforeach
                        <option value="__custom" @selected($isCustomGuestSource)>Lainnya</option>
                    </select>
                    <input
                        id="guest-source-custom"
                        type="text"
                        name="guest_source_custom"
                        value="{{ $customGuestSource }}"
                        maxlength="255"
                        placeholder="Masukkan sumber tamu"
                        @if(!$isCustomGuestSource) disabled hidden @endif
                        @if($isCustomGuestSource) required @endif
                    >
                    <small>Pilih sumber yang tersedia atau pilih Lainnya untuk menambahkan sumber baru.</small>

                </div>

                <div class="form-group">

                    <label for="order-type">Lokasi Tujuan</label>

                    <select id="order-type" name="order_type" required>
                        <option value="">-- Pilih Lokasi Tujuan --</option>
                        @foreach(['Bali', 'Luar Bali', 'Ekspor'] as $orderType)
                            <option
                                value="{{ $orderType }}"
                                @selected(old('order_type', $order->order_type) === $orderType)
                            >
                                {{ $orderType }}
                            </option>
                        @endforeach
                    </select>

                </div>


                <div class="form-group">

                    <label>No. Telpon</label>

                    <input
                        type="text"
                        name="phone"
                        id="guest-phone"
                        value="{{ old('phone', $order->phone) }}"
                    >

                </div>

                <div
                    class="form-group order-form-deadline-control"
                    data-deadline-control
                    data-deadline-today="{{ today()->toDateString() }}"
                    data-deadline-minimum-days="1"
                >
                    <div class="order-edit-deadline-fields">
                        <div>
                            <label for="deadline-date">Deadline</label>
                            <input
                                id="deadline-date"
                                type="date"
                                class="date-input"
                                name="deadline"
                                value="{{ old('deadline', $order->deadline?->format('Y-m-d')) }}"
                                min="{{ today()->addDay()->toDateString() }}"
                                data-deadline-date
                            >
                        </div>
                        <div>
                            <label for="deadline-days">Dalam hari</label>
                            <input
                                id="deadline-days"
                                type="number"
                                min="1"
                                step="1"
                                data-deadline-days
                                aria-label="Jumlah hari sampai deadline"
                            >
                        </div>
                    </div>
                    <small>Ubah jumlah hari atau tanggal; nilai lainnya akan menyesuaikan.</small>
                    <details
                        class="order-edit-deadline-reason"
                        @if(old('deadline_change_reason') || $errors->has('deadline_change_reason')) open @endif
                    >
                        <summary>Alasan perubahan deadline</summary>
                        <label for="deadline-change-reason">Alasan percepatan deadline</label>
                        <textarea
                            id="deadline-change-reason"
                            name="deadline_change_reason"
                            maxlength="1000"
                            rows="2"
                            aria-describedby="deadline-change-reason-help"
                        >{{ old('deadline_change_reason') }}</textarea>
                        <small id="deadline-change-reason-help">
                            @if($hasProductionWorkItems)
                                Wajib diisi jika deadline dipercepat saat ada produk berstatus Produksi.
                            @else
                                Wajib diisi jika percepatan deadline memerlukan persetujuan PF.
                            @endif
                        </small>
                    </details>
                    @if($order->pending_deadline)
                        <small>
                            Pengajuan sebelumnya: {{ $order->pending_deadline->format('M j Y') }}.
                            Pengajuan baru akan memperbarui pengajuan tersebut.
                        </small>
                    @endif

                </div>


                <div class="form-group">

                    <label>Status Order</label>

                    <span class="order-form-status">{{ $order->status === 'None' ? 'New' : $order->status }}</span>

                </div>

            </div>


            <details
                class="order-form-optional-fields"
                @if(old('guest_address') || old('note') || $errors->has('guest_address') || $errors->has('note')) open @endif
            >
                <summary>Alamat dan catatan tambahan</summary>
                <div class="order-form-optional-grid">
                    <div class="form-group">
                        <label for="guest-address">Alamat Tamu (opsional)</label>
                        <textarea id="guest-address" name="guest_address" rows="2">{{ old('guest_address', $order->guest?->address) }}</textarea>
                    </div>
                    <div class="form-group">
                        <label for="order-note">Catatan Order (opsional)</label>
                        <textarea id="order-note" name="note" rows="2">{{ old('note', $order->note) }}</textarea>
                    </div>
                </div>
            </details>

        </div>


        {{-- PRODUCTS --}}

        <div class="card order-form-section">

            <div class="order-form-product-heading">

                <h2>List Produk</h2>

                <button
                    type="button"
                    class="btn btn-success"
                    onclick="addProduct()"
                >
                    + Tambah produk
                </button>

            </div>


            <div class="table-wrapper order-form-products-table">
                <table>

                <thead>

                    <tr data-existing-order-row>

                        <th>Produk</th>
                        <th>Kategori</th>
                        <th>Ukuran / Warna</th>
                        <th>Harga / Qty</th>
                        <th>Sumber</th>
                        <th>Status</th>
                        <th>Gambar</th>
                        <th>Aksi</th>

                    </tr>

                </thead>


                <tbody id="product-container">

                @foreach ($order->items as $index => $item)

                    @php
                        $itemIsLocked = in_array($item->status, ['Produksi', 'Proses Kirim', 'Distribusi', 'Finishing', 'Dalam Perjalanan', 'Packing', 'Ready'], true)
                        || in_array($item->factory_status, ['Produksi', 'Proses Kirim', 'Distribusi', 'Finishing', 'Packing', 'Ready'], true)
                        || (int) $item->qty_completed > 0;
                    @endphp
                    <tr>

                        <input
                            type="hidden"
                            name="items[{{ $index }}][id]"
                            value="{{ $item->id }}"
                        >


                        <td data-label="Produk">

                            <div class="order-product-identity">
                            @if($itemIsLocked)
                                <span class="order-product-locked-name">
                                    <span class="order-product-inline-images" aria-label="Foto produk">
                                        @foreach(array_filter([$item->image ?? $item->catalogProduct?->image]) as $imagePath)
                                            <img src="{{ asset('storage/'.$imagePath) }}" alt="Foto produk {{ $item->product }}" loading="lazy">
                                        @endforeach
                                    </span>
                                    {{ $item->product }}
                                </span>
                                <span class="order-form-subfield">
                                    <span>SKU</span>
                                    <span class="order-product-sku">{{ $item->sku ?: '—' }}</span>
                                </span>
                                <input type="hidden" name="items[{{ $index }}][product]" value="{{ $item->product }}">
                                <input type="hidden" name="items[{{ $index }}][product_id]" value="{{ $item->product_id }}">
                                <input type="hidden" name="items[{{ $index }}][sku]" value="{{ $item->sku }}">
                            @else
                            <div class="product-selector">
                                <span class="order-product-inline-images" data-order-product-images @if(blank($item->image ?? $item->catalogProduct?->image)) hidden @endif aria-label="Foto produk">
                                    @foreach(array_filter([$item->image ?? $item->catalogProduct?->image]) as $imagePath)
                                        <img src="{{ asset('storage/'.$imagePath) }}" alt="Foto produk {{ $item->product }}" loading="lazy">
                                    @endforeach
                                </span>
                                <input
                                    id="product-input-{{ $index }}"
                                    type="text"
                                    name="items[{{ $index }}][product]"
                                    autocomplete="off"
                                    role="combobox"
                                    aria-autocomplete="list"
                                    aria-expanded="false"
                                    aria-controls="product-suggestions-{{ $index }}"
                                    placeholder="Nama produk"
                                    oninput="handleProductInput(this)"
                                    onfocus="showProductSuggestions(this)"
                                    onkeydown="handleProductSuggestionKeydown(event, this)"
                                    onblur="closeProductSuggestions(this)"
                                    value="{{ $item->product }}"
                                    required
                                >
                                <input
                                    type="hidden"
                                    name="items[{{ $index }}][product_id]"
                                    class="catalog-product-id"
                                    value="{{ $item->product_id }}"
                                >
                                <div
                                    id="product-suggestions-{{ $index }}"
                                    class="product-suggestions"
                                    role="listbox"
                                    hidden
                                ></div>
                            </div>
                            <label class="order-form-subfield">
                                <span>SKU</span>
                                <input
                                    type="text"
                                    class="order-product-sku-input"
                                    name="items[{{ $index }}][sku]"
                                    value="{{ old("items.$index.sku", $item->sku) }}"
                                    maxlength="100"
                                    aria-label="SKU produk (opsional)"
                                    placeholder="SKU"
                                >
                            </label>
                            @endif
                            </div>
                        </td>


                        <td data-label="Kategori">

                            @if($itemIsLocked)
                                {{ $item->category?->name ?? '-' }}
                                <input type="hidden" name="items[{{ $index }}][category_id]" value="{{ $item->category_id }}">
                            @else
                            <div class="category-wrapper">

                                <input
                                    type="text"
                                    class="category-search"
                                    list="category-options"
                                    autocomplete="off"
                                    placeholder="Kategori"
                                    value="{{ $item->category?->name }}"
                                    oninput="updateCategoryId(this)"
                                >

                                <input
                                    type="hidden"
                                    name="items[{{ $index }}][category_id]"
                                    value="{{ $item->category_id }}"
                                >


                                @if(auth()->user()->canAccessMenu('categories'))
                                    <button
                                        type="button"
                                        class="btn btn-success icon-button order-category-add-button"
                                        aria-label="Tambah kategori"
                                        title="Tambah kategori"
                                        onclick="openCategoryModal(this)"
                                    >
                                        <x-layout.icon name="plus" />
                                    </button>
                                @endif

                            </div>
                            @endif

                        </td>


                        <td data-label="Ukuran / Warna">
                            <div class="order-form-field-stack">
                                <div class="order-form-subfield">
                                    @if($itemIsLocked)
                                        {{ $item->dimensions ?? '—' }}
                                        <input type="hidden" name="items[{{ $index }}][dimensions]" value="{{ $item->dimensions }}">
                                    @else
                                        <input
                                            type="text"
                                            name="items[{{ $index }}][dimensions]"
                                            value="{{ old("items.$index.dimensions", $item->dimensions) }}"
                                            data-furniture-dimensions
                                            aria-label="Ukuran produk"
                                            placeholder="Contoh: 10 10 10"
                                            maxlength="100"
                                            required
                                        >
                                    @endif
                                </div>
                                <div class="order-form-subfield">
                                    <span>Warna</span>
                                    @if($itemIsLocked)
                                        {{ $item->color ?? '-' }}
                                        <input type="hidden" name="items[{{ $index }}][color]" value="{{ $item->color }}">
                                    @else
                                        <div class="category-wrapper">
                                            <input
                                                type="text"
                                                name="items[{{ $index }}][color]"
                                                class="color-search"
                                                list="color-options"
                                                autocomplete="off"
                                                aria-label="Warna produk"
                                                placeholder="Warna"
                                                value="{{ $item->color }}"
                                                oninput="updateCatalogProductForColor(this)"
                                            >
                                            <button
                                                type="button"
                                                class="btn btn-success"
                                                onclick="openColorModal(this)"
                                                aria-label="Tambah warna"
                                                title="Tambah warna"
                                            >
                                                +
                                            </button>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </td>

                        <td data-label="Harga / Qty">
                            <div class="order-form-field-stack">
                                <div class="order-form-subfield">
                                    @if($itemIsLocked)
                                        Rp {{ number_format((float) $item->price, 0, ',', '.') }}
                                        <input type="hidden" name="items[{{ $index }}][price]" value="{{ $item->price }}">
                                    @else
                                        <input
                                            type="text"
                                            inputmode="decimal"
                                            class="price-input"
                                            name="items[{{ $index }}][price]"
                                            value="{{ $item->price }}"
                                            aria-label="Harga produk"
                                            required
                                            data-clear-zero-on-focus
                                            oninput="formatPriceInput(this); calculateTotal()"
                                        >
                                    @endif
                                </div>
                                <div class="order-form-subfield">
                                    <span>Qty</span>
                                    @if($itemIsLocked)
                                        {{ $item->qty }}
                                        <input type="hidden" name="items[{{ $index }}][qty]" value="{{ $item->qty }}">
                                        @if($salesWorkflow && ($item->factory_handover_at !== null
                                            || (int) $item->quality_good_quantity > 0
                                            || (int) $item->quality_damaged_quantity > 0
                                            || (int) $item->quality_short_quantity > 0))
                                            <small class="order-edit-receipt-progress">
                                                Sudah diterima bagus: {{ (int) $item->quality_good_quantity }} unit<br>
                                                Belum diterima bagus: {{ max(0, (int) $item->qty - (int) $item->quality_good_quantity) }} unit
                                            </small>
                                        @endif
                                    @else
                                        <input
                                            type="number"
                                            name="items[{{ $index }}][qty]"
                                            value="{{ $item->qty }}"
                                            min="1"
                                            aria-label="Jumlah produk"
                                            required
                                            oninput="calculateTotal()"
                                        >
                                    @endif
                                </div>
                            </div>
                        </td>


                        <td data-label="Sumber">

                            @if($itemIsLocked)
                                {{ $item->source }}
                                <input type="hidden" name="items[{{ $index }}][source]" value="{{ $item->source }}" data-user-selected="true">
                            @elseif(in_array($item->source, ['Mix', 'Service'], true))
                                {{ $item->source }}
                                <input type="hidden" name="items[{{ $index }}][source]" value="{{ $item->source }}" data-user-selected="true">
                            @else
                                {{ $item->source }}
                                <input type="hidden" name="items[{{ $index }}][source]" value="{{ $item->source }}" data-user-selected="true">
                            @endif
                            <input type="hidden" name="items[{{ $index }}][stock_stage]" value="{{ $item->stock_stage ?? 'finished' }}" data-user-selected="true">

                        </td>


                        <td data-label="Status">

                            @if($itemIsLocked)
                                {{ $item->status }}
                                <input type="hidden" name="items[{{ $index }}][status]" value="{{ $item->status }}">
                            @else
                            <select
                                name="items[{{ $index }}][status]"
                                data-original-status="{{ $item->status }}"
                                data-status-photo-select
                            >

                                @foreach(['None','Produksi'] as $status)

                                    <option
                                        value="{{ $status }}"
                                        @selected($item->status === $status)
                                    >
                                        {{ $status }}
                                    </option>

                                @endforeach

                            </select>
                            @if($item->status === 'Distribusi')
                                <label class="product-rework-comment-field rework-comment-field" data-rework-comment hidden>
                                    Komentar pengembalian ke Produksi
                                    <textarea
                                        name="items[{{ $index }}][comment]"
                                        class="rework-comment-input"
                                        rows="2"
                                        maxlength="2000"
                                    >{{ old("items.$index.comment") }}</textarea>
                                </label>
                                @error("items.$index.comment")
                                    <span class="form-error">{{ $message }}</span>
                                @enderror
                            @endif
                            @endif

                        </td>

                        <td class="order-form-image-cell" data-label="Gambar">
                            @php
                                $catalogMockupPaths = $item->catalogProduct?->mockupPaths() ?? [];
                                $factoryMockupPath = $item->factory_drawing_image ?? $item->catalogProduct?->factory_mockup;
                            @endphp
                            <div
                                class="order-mockup-gallery"
                                data-catalog-mockup-preview
                                @if($catalogMockupPaths === [] && blank($factoryMockupPath)) hidden @endif
                            >
                                @foreach($catalogMockupPaths as $mockupIndex => $mockupPath)
                                    <img
                                        class="product-catalog-photo"
                                        src="{{ asset('storage/'.$mockupPath) }}"
                                        alt="Gambar 1 · Mockup PB {{ $item->product }}"
                                        @if($mockupIndex > 0) data-additional-catalog-mockup hidden @endif
                                    >
                                @endforeach
                                @if(filled($factoryMockupPath))
                                    <img
                                        class="product-catalog-photo"
                                        src="{{ asset('storage/'.$factoryMockupPath) }}"
                                        alt="Gambar 2 · Mockup PF {{ $item->product }}"
                                        loading="lazy"
                                    >
                                @endif
                                @if(count($catalogMockupPaths) > 1)
                                    <button
                                        type="button"
                                        class="btn order-mockup-gallery-toggle"
                                        data-catalog-mockup-toggle
                                        aria-expanded="false"
                                    >Gambar lain</button>
                                @endif
                            </div>
                            <div class="order-status-photo-preview" data-status-photo-preview hidden></div>
                            @if($itemIsLocked)
                                <small class="order-form-image-hint">Mockup terkunci setelah Produksi</small>
                            @else
                                <div class="order-edit-status-upload">
                                    <label class="order-file-picker">
                                        <span>Choose File</span>
                                        <input
                                            id="status-image-{{ $item->id }}"
                                            type="file"
                                            name="items[{{ $index }}][status_images][]"
                                            accept="image/jpeg,image/png,image/webp"
                                            aria-label="Choose File"
                                            multiple
                                            data-status-photo-input
                                        >
                                    </label>
                                    <span>Maks. 10 Foto</span>
                                    <span class="order-dp-minimum-warning" data-order-dp-warning hidden>
                                        DP minimal 10% untuk mulai produksi.
                                    </span>
                                </div>
                                @error("items.$index.status_images")
                                    <span class="form-error">{{ $message }}</span>
                                @enderror
                            @endif
                        </td>

                        <td data-label="Aksi">

                            @if($itemIsLocked)
                                <span class="muted">Terkunci</span>
                            @else
                            <button
                                type="button"
                                class="btn btn-danger icon-button"
                                aria-label="Hapus produk"
                                title="Hapus produk"
                                onclick="removeProduct(this)"
                            >
                                <x-layout.icon name="trash" />
                            </button>
                            @endif

                        </td>

                    </tr>

                @endforeach
                </tbody>
                </table>
            </div>


            <div class="order-form-product-total">
                <strong>Total: Rp <span id="total-display">0</span></strong>
            </div>

            <div class="form-group order-payment-field order-form-payment-field">
                <strong>Sudah dibayar: Rp {{ number_format((float) $order->paid_amount, 0, '.', ',') }}</strong>
                <small>Riwayat dan cicilan baru dikelola dari halaman detail order agar tanggal setiap pembayaran tercatat.</small>
                <a class="btn" href="{{ route('orders.show', $order) }}">Kelola pembayaran</a>
            </div>

        </div>


        <div class="order-form-actions">
            <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
            <a href="{{ route('orders.index') }}" class="btn btn-secondary">Batal</a>
        </div>

    </form>

</div>

@if($salesWorkflow)
    <details class="card order-edit-secondary order-item-cancellation-management">
        <summary class="order-edit-secondary-summary">
            <span>Permintaan Pembatalan Produk</span>
            <span class="order-edit-secondary-meta">{{ $order->items->count() }} produk</span>
        </summary>
        <div class="order-edit-secondary-content">
        @if($order->items->contains(fn ($item) => $item->cancellationRequests->contains(fn ($cancellation) => $cancellation->decision === 'pending')))
            <div class="cancellation-alert cancellation-alert-compact" role="alert">
                <span class="cancellation-alert-icon" aria-hidden="true">!</span>
                <div>
                    <strong>Tahan perubahan produk</strong>
                    <p>Jangan lanjutkan produksi atau mengubah jumlah produk sampai PF memutuskan permintaan cancel.</p>
                </div>
            </div>
        @endif
        @foreach($order->items as $item)
            @php
                $pendingCancellationQuantity = $item->cancellationRequests->where('decision', 'pending')->sum('quantity');
            @endphp
            <div class="order-item-cancellation-management-row">
                <strong>{{ $item->product }}</strong>
                @foreach($item->cancellationRequests as $cancellation)
                    @php
                        $cancellationLabels = [
                        'pending' => 'Menunggu keputusan PF',
                        'approved' => 'Disetujui tanpa stok',
                        'stock' => 'Dialihkan ke stok PF',
                        'rejected' => 'Ditolak PF',
                        'ready_stock' => 'Dibatalkan dan masuk stok',
                        'ready_cancelled' => 'Dibatalkan tanpa stok',
                        ];
                    @endphp
                    <small class="cancellation-history-line">
                        Pembatalan {{ $cancellation->quantity }} unit · {{ $cancellationLabels[$cancellation->decision] ?? $cancellation->decision }}
                        @if($cancellation->stock_stage)
                            · {{ $cancellation->stock_stage === 'raw' ? 'Stok mentah' : 'Stok finishing' }}
                        @endif
                        @if($cancellation->decision_note)
                            · {{ $cancellation->decision_note }}
                        @endif
                    </small>
                @endforeach
                @if($order->status !== 'Cancel' && (int) $item->qty > $pendingCancellationQuantity)
                    <form
                        action="{{ route('order-items.cancellations.store', $item) }}"
                        method="POST"
                        class="compact-form order-item-cancellation"
                    >
                        @csrf
                        <label for="cancel-quantity-{{ $item->id }}">Jumlah batal</label>
                        <input
                            id="cancel-quantity-{{ $item->id }}"
                            type="number"
                            name="quantity"
                            min="1"
                            max="{{ (int) $item->qty - $pendingCancellationQuantity }}"
                            value="1"
                            required
                        >
                        <label for="cancel-reason-{{ $item->id }}">Alasan</label>
                        <input id="cancel-reason-{{ $item->id }}" name="reason" maxlength="1000" placeholder="Tulis alasan singkat">
                        <button type="submit" class="btn btn-primary">Ajukan cancel</button>
                    </form>
                @endif
            </div>
        @endforeach
        </div>
    </details>

    @if($order->items->contains(fn ($item) => $item->source !== 'Stock'))
        <details
            class="card order-edit-secondary order-item-cancellation-management"
            @if(session('success') || $errors->has('pb_images')) open @endif
        >
            <summary class="order-edit-secondary-summary">
                <span>Kelola foto PB</span>
                <span class="order-edit-secondary-meta">{{ $productPhotoCount }} foto tersimpan</span>
            </summary>
            <div class="order-edit-secondary-content">
                <p class="muted">Foto PB tersimpan ditampilkan di sini. Hapus foto yang ingin diganti, lalu unggah foto baru.</p>
                @foreach($order->items as $item)
                    @if($item->source !== 'Stock')
                        <div class="order-item-cancellation-management-row" data-photo-management-row>
                            <strong>{{ $item->product }}</strong>
                            <div class="order-edit-photo-actions">
                                @forelse($item->status_evidence_images as $imageIndex => $imagePath)
                                    <div class="order-edit-pb-photo">
                                        <button type="button" class="order-mockup-image-button" data-open-order-image onclick="openOrderImagePopup(this)" aria-label="Buka foto PB {{ $imageIndex + 1 }} {{ $item->product }}">
                                            <img
                                                class="product-catalog-photo"
                                                src="{{ asset('storage/'.$imagePath) }}"
                                                alt="Foto PB {{ $imageIndex + 1 }} {{ $item->product }}"
                                                loading="lazy"
                                            >
                                        </button>
                                        <span>Foto PB {{ $imageIndex + 1 }}</span>
                                        @if($order->status !== 'Cancel')
                                            <form
                                                action="{{ route('order-products.images.destroy', [$item, 'pb', $imageIndex]) }}"
                                                method="POST"
                                                onsubmit="return confirm('Hapus foto PB dari order ini dan katalog produk?')"
                                            >
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="icon-button delete-button" aria-label="Hapus foto PB {{ $imageIndex + 1 }} {{ $item->product }}" title="Hapus foto PB">
                                                    <x-layout.icon name="trash" />
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                @empty
                                    <span class="muted">Belum ada foto PB.</span>
                                @endforelse
                            </div>
                            @if($order->status !== 'Cancel')
                                <form
                                    action="{{ route('order-products.pb-images.update', $item) }}"
                                    method="POST"
                                    enctype="multipart/form-data"
                                    class="compact-form order-pb-image-upload"
                                >
                                    @csrf
                                    @method('PATCH')
                                    <div class="order-edit-status-upload order-pb-image-picker">
                                        <label class="order-file-picker">
                                            <span>Choose File</span>
                                            <input
                                                type="file"
                                                name="pb_images[]"
                                                accept="image/jpeg,image/png,image/webp"
                                                multiple
                                                aria-label="Tambah foto PB {{ $item->product }}"
                                                data-status-photo-input
                                            >
                                        </label>
                                        <span>Foto baru ditambahkan · Maks. 10 foto total</span>
                                    </div>
                                    <div class="order-status-photo-preview" data-status-photo-preview hidden></div>
                                    <button type="submit" class="btn">Tambah foto PB</button>
                                </form>
                            @endif
                        </div>
                    @endif
                @endforeach
            </div>
        </details>
    @endif
@endif

<details
    class="card order-edit-secondary order-discussion"
    id="order-discussion"
    @if(session('success') || $errors->any()) open @endif
>
    <summary class="order-edit-secondary-summary">
        <span>Diskusi Order</span>
        <span class="order-edit-secondary-meta">Buka untuk melihat percakapan</span>
    </summary>
    <div class="order-edit-secondary-content">
        <p class="muted">Kirim dan balas diskusi tanpa meninggalkan halaman edit order.</p>
        @if(session('success'))
            <div class="message" role="status">{{ session('success') }}</div>
        @endif
        @include('orders.partials.comment-list', ['order' => $order, 'returnTo' => 'edit'])
        @include('orders.partials.comment-composer', ['order' => $order, 'returnTo' => 'edit'])
    </div>
</details>

<datalist id="guest-options">
    @foreach($guests as $guest)
        <option value="{{ $guest->name }}"></option>
    @endforeach
</datalist>


<datalist id="category-options">
    @foreach($categories as $category)
        <option value="{{ $category->name }}"></option>
    @endforeach
</datalist>

<datalist id="color-options">
    @foreach($colors as $color)
        <option value="{{ $color }}"></option>
    @endforeach
</datalist>


{{-- MODAL --}}

<div
    id="categoryModal"
    class="modal"
>

    <div class="modal-content">

        <h2>Add New Category</h2>

        <div
            id="category-error"
            style="color:red;"
        ></div>

        <div class="form-group">

            <label>Category Name</label>

            <input
                type="text"
                id="new-category-name"
            >

        </div>


        <button
            type="button"
            class="btn btn-success"
            onclick="saveCategory()"
        >
            Save Category
        </button>


        <button
            type="button"
            class="btn btn-secondary"
            onclick="closeCategoryModal()"
        >
            Cancel
        </button>

    </div>

</div>


<div
    id="colorModal"
    class="modal"
>

    <div class="modal-content">

        <h2>Add New Color</h2>

        <div id="color-error" style="color:red;"></div>

        <div class="form-group">

            <label>Color Name</label>

            <input
                type="text"
                id="new-color-name"
            >

        </div>


        <button
            type="button"
            class="btn btn-success"
            onclick="saveColor()"
        >
            Save Color
        </button>


        <button
            type="button"
            class="btn btn-secondary"
            onclick="closeColorModal()"
        >
            Cancel
        </button>

    </div>

</div>


<div
    id="guestModal"
    class="modal"
>

    <div class="modal-content">

        <h2>Add New Guest</h2>

        <div id="guest-error" style="color:red;"></div>

        <div class="form-group">
            <label>Nama Tamu</label>
            <input type="text" id="new-guest-name" required>
        </div>

        <button type="button" class="btn btn-success" onclick="saveGuest()">
            Save Guest
        </button>

        <button type="button" class="btn btn-secondary" onclick="closeGuestModal()">
            Cancel
        </button>

    </div>

</div>


<script>

    let productIndex = {{ $order->items->count() }};

    let activeCategoryInput = null;
    let activeColorInput = null;
    let activeGuestInput = null;


    const categories = @json($categories);
    const productOptions = @json($productOptions);
    const catalogProducts = @json($catalogProducts);
    const guests = @json($guests);


    function formatPriceInput(input, trimTrailingZeros = false)
    {
        const cursorPosition = input.selectionStart ?? input.value.length;
        const textBeforeCursor = input.value.slice(0, cursorPosition);
        const normalizedValue = input.value
            .replace(/,/g, '')
            .replace(/[^\d.]/g, '');
        const decimalPosition = normalizedValue.indexOf('.');
        const integerPart = decimalPosition === -1
            ? normalizedValue
            : normalizedValue.slice(0, decimalPosition);
        let decimalPart = decimalPosition === -1
            ? ''
            : normalizedValue.slice(decimalPosition + 1).replace(/\./g, '').slice(0, 2);

        if (trimTrailingZeros) {
            decimalPart = decimalPart.replace(/0+$/, '');
        }

        const hasDecimal = decimalPosition !== -1
            && (!trimTrailingZeros || decimalPart.length > 0);
        const formattedInteger = integerPart.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        const formattedValue = hasDecimal
            ? `${formattedInteger || '0'}.${decimalPart}`
            : formattedInteger;

        input.value = formattedValue;

        if (document.activeElement !== input) {
            return;
        }

        const digitsBeforeCursor = textBeforeCursor.replace(/\D/g, '').length;
        let nextCursorPosition = 0;
        let digitsSeen = 0;

        while (nextCursorPosition < formattedValue.length && digitsSeen < digitsBeforeCursor) {
            if (/\d/.test(formattedValue[nextCursorPosition])) {
                digitsSeen++;
            }

            nextCursorPosition++;
        }

        if (textBeforeCursor.includes('.') && formattedValue[nextCursorPosition] === '.') {
            nextCursorPosition++;
        }

        input.setSelectionRange(nextCursorPosition, nextCursorPosition);
    }


    function addProduct()
    {
        const container =
            document.getElementById('product-container');

        const row =
            document.createElement('tr');


        row.innerHTML = `

            <td data-label="Produk">

                <div class="order-product-identity">
                    <div class="product-selector">
                        <span class="order-product-inline-images" data-order-product-images hidden aria-label="Foto produk"></span>
                        <input
                            type="text"
                            name="items[${productIndex}][product]"
                            autocomplete="off"
                            role="combobox"
                            aria-autocomplete="list"
                            aria-expanded="false"
                            aria-controls="product-suggestions-${productIndex}"
                            placeholder="Nama produk"
                            oninput="handleProductInput(this)"
                            onfocus="showProductSuggestions(this)"
                            onkeydown="handleProductSuggestionKeydown(event, this)"
                            onblur="closeProductSuggestions(this)"
                            required
                        >
                        <input
                            type="hidden"
                            name="items[${productIndex}][product_id]"
                            class="catalog-product-id"
                        >
                        <div
                            id="product-suggestions-${productIndex}"
                            class="product-suggestions"
                            role="listbox"
                            hidden
                        ></div>
                    </div>
                    <label class="order-form-subfield">
                        <span>SKU</span>
                        <input
                            type="text"
                            class="order-product-sku-input"
                            name="items[${productIndex}][sku]"
                            maxlength="100"
                            aria-label="SKU produk (opsional)"
                            placeholder="SKU"
                        >
                    </label>
                </div>
            </td>

            <td data-label="Kategori">

                <div class="category-wrapper">

                    <input
                        type="text"
                        class="category-search"
                        list="category-options"
                        autocomplete="off"
                        placeholder="Kategori"
                        oninput="updateCategoryId(this)"
                    >

                    <input
                        type="hidden"
                        name="items[${productIndex}][category_id]"
                    >

                    <button
                        type="button"
                        class="btn btn-success icon-button order-category-add-button"
                        aria-label="Tambah kategori"
                        title="Tambah kategori"
                        onclick="openCategoryModal(this)"
                    >
                        <x-layout.icon name="plus" />
                    </button>

                </div>

            </td>

            <td data-label="Ukuran / Warna">
                <div class="order-form-field-stack">
                    <label class="order-form-subfield">
                        <input
                            type="text"
                            name="items[${productIndex}][dimensions]"
                            data-furniture-dimensions
                            aria-label="Ukuran produk"
                            placeholder="Contoh: 10 10 10"
                            maxlength="100"
                            required
                        >
                    </label>
                    <div class="order-form-subfield">
                        <span>Warna</span>
                        <div class="category-wrapper">
                            <input
                                type="text"
                                name="items[${productIndex}][color]"
                                class="color-search"
                                list="color-options"
                                autocomplete="off"
                                aria-label="Warna produk"
                                placeholder="Warna"
                                oninput="updateCatalogProductForColor(this)"
                            >
                            <button
                                type="button"
                                class="btn btn-success"
                                onclick="openColorModal(this)"
                                aria-label="Tambah warna"
                                title="Tambah warna"
                            >
                                +
                            </button>
                        </div>
                    </div>
                </div>
            </td>

            <td data-label="Harga / Qty">
                <div class="order-form-field-stack">
                    <label class="order-form-subfield">
                        <input
                            type="text"
                            inputmode="decimal"
                            class="price-input"
                            name="items[${productIndex}][price]"
                            value="0"
                            aria-label="Harga produk"
                            required
                            data-money-input
                            data-clear-zero-on-focus
                            oninput="formatPriceInput(this); calculateTotal()"
                        >
                    </label>
                    <label class="order-form-subfield">
                        <span>Qty</span>
                        <input
                            type="number"
                            name="items[${productIndex}][qty]"
                            value="1"
                            min="1"
                            aria-label="Jumlah produk"
                            required
                            oninput="refreshStockSources(); calculateTotal()"
                        >
                    </label>
                </div>
            </td>

            <td data-label="Sumber">

                <select
                    name="items[${productIndex}][source]"
                    aria-label="Sumber produk"
                    onchange="this.dataset.userSelected = 'true'; refreshStockSources()"
                >
                    <option value="Stock">Stock</option>
                    <option value="Order" selected>Order</option>
                </select>
                <div data-stock-stage-controls hidden>
                    <select
                        name="items[${productIndex}][stock_stage]"
                        aria-label="Kondisi stok"
                        onchange="this.dataset.userSelected = 'true'; refreshStockSources()"
                    >
                        <option value="finished">Finishing</option>
                        <option value="raw">Mentah</option>
                    </select>
                </div>
                <small data-stock-source-label>Order · Produksi PF</small>

            </td>

            <td data-label="Status">
                New
                <input type="hidden" name="items[${productIndex}][status]" value="None">
            </td>

            <td class="order-form-image-cell" data-label="Gambar">
                <div
                    class="order-mockup-gallery"
                    data-catalog-mockup-preview
                    hidden
                ></div>
                <div class="order-status-photo-preview" data-status-photo-preview hidden></div>
                <div class="order-edit-status-upload">
                    <label class="order-file-picker">
                        <span>Choose File</span>
                        <input
                            type="file"
                            name="items[${productIndex}][status_images][]"
                            accept="image/jpeg,image/png,image/webp"
                            aria-label="Choose File"
                            multiple
                            data-status-photo-input
                        >
                    </label>
                    <span>Maks. 10 Foto</span>
                </div>
            </td>

            <td data-label="Aksi">

                <button
                    type="button"
                    class="btn btn-danger icon-button"
                    aria-label="Hapus produk"
                    title="Hapus produk"
                    onclick="removeProduct(this)"
                >
                    <x-layout.icon name="trash" />
                </button>

            </td>
        `;


        container.appendChild(row);
        updateStockSource(row);

        formatPriceInput(row.querySelector('[name*="[price]"]'), true);

        productIndex++;

        calculateTotal();
    }


    function removeProduct(button)
    {
        button.closest('tr').remove();

        refreshStockSources();
        calculateTotal();
    }


    function calculateTotal()
    {
        let total = 0;


        document
            .querySelectorAll('#product-container tr')
            .forEach(row => {

                const qty =
                    parseFloat(
                        row.querySelector('[name*="[qty]"]')?.value
                    ) || 0;


                const price =
                    parseFloat(
                        row.querySelector('[name*="[price]"]')?.value.replace(/,/g, '')
                    ) || 0;


                total += qty * price;

            });


        document.getElementById('total-display').innerText =
            new Intl.NumberFormat('id-ID').format(total);
    }


    function updateCategoryId(input)
    {
        const matchingCategory = categories.find(category =>
            category.name.toLocaleLowerCase() === input.value.trim().toLocaleLowerCase()
        );

        input.closest('.category-wrapper')
            .querySelector('[name$="[category_id]"]').value = matchingCategory?.id ?? '';
    }

    function productSuggestions()
    {
        const catalogSuggestions = catalogProducts.flatMap(product => {
            const colors = (product.colors ?? []).filter(Boolean);

            return (colors.length ? colors : ['']).map(color => ({
                id: product.id,
                name: product.name,
                color,
            }));
        });
        const catalogVariants = new Set(catalogSuggestions.map(suggestion =>
            `${suggestion.name.toLocaleLowerCase()}\u0000${suggestion.color.toLocaleLowerCase()}`
        ));

        return [
            ...catalogSuggestions,
            ...productOptions
                .filter(product => !catalogVariants.has(
                    `${product.name.toLocaleLowerCase()}\u0000${(product.color ?? '').toLocaleLowerCase()}`
                ))
                .map(product => ({
                    id: null,
                    name: product.name,
                    color: product.color ?? '',
                })),
        ];
    }

    function renderProductSuggestions(input)
    {
        const menu = input.closest('.product-selector').querySelector('[role="listbox"]');
        const query = input.value.trim().toLocaleLowerCase();
        const suggestions = productSuggestions()
            .filter(suggestion => `${suggestion.name} ${suggestion.color}`.toLocaleLowerCase().includes(query));

        menu.replaceChildren();
        input.removeAttribute('aria-activedescendant');

        if (suggestions.length === 0) {
            menu.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            return;
        }

        suggestions.forEach((suggestion, index) => {
            const option = document.createElement('button');
            option.type = 'button';
            option.tabIndex = -1;
            option.id = `${menu.id}-option-${index}`;
            option.className = 'product-suggestion-option';
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            option.setAttribute(
                'aria-label',
                `${suggestion.name}, ${suggestion.color || 'tanpa warna'}`
            );

            const name = document.createElement('span');
            name.className = 'product-suggestion-name';
            name.textContent = suggestion.name;

            const color = document.createElement('small');
            color.className = 'product-suggestion-color';
            color.textContent = suggestion.color || 'Tanpa warna';

            option.append(name, color);
            option.addEventListener('pointerdown', event => event.preventDefault());
            option.addEventListener('click', () => {
                input.value = suggestion.name;
                updateProductDetails(input, suggestion.id ?? '', suggestion.color);

                closeProductSuggestions(input);
                input.focus();
            });
            menu.appendChild(option);
        });

        menu.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        positionProductSuggestions(input);
    }

    function positionProductSuggestions(input)
    {
        const menu = input.closest('.product-selector').querySelector('[role="listbox"]');
        if (menu.hidden) {
            return;
        }

        const inputBounds = input.getBoundingClientRect();
        const menuWidth = Math.min(Math.max(inputBounds.width, 240), window.innerWidth - 16);
        menu.style.width = `${menuWidth}px`;
        menu.style.left = `${Math.max(8, Math.min(inputBounds.left, window.innerWidth - menuWidth - 8))}px`;

        const menuHeight = menu.getBoundingClientRect().height;
        const spaceBelow = window.innerHeight - inputBounds.bottom;
        const top = spaceBelow >= menuHeight + 8
            ? inputBounds.bottom + 4
            : inputBounds.top >= menuHeight + 8
            ? inputBounds.top - menuHeight - 4
            : 8;
        menu.style.top = `${Math.max(8, top)}px`;
    }

    function showProductSuggestions(input)
    {
        renderProductSuggestions(input);
    }

    function handleProductInput(input)
    {
        updateProductDetails(input);
        renderProductSuggestions(input);
    }

    function handleProductSuggestionKeydown(event, input)
    {
        const menu = input.closest('.product-selector').querySelector('[role="listbox"]');

        if (event.key === 'Escape') {
            closeProductSuggestions(input);
            return;
        }

        if (event.key === 'Enter' && ! menu.hidden) {
            const activeOption = menu.querySelector('[aria-selected="true"]')
                ?? menu.querySelector('[role="option"]');
            if (activeOption) {
                event.preventDefault();
                activeOption.click();
            }

            return;
        }

        if (! ['ArrowDown', 'ArrowUp'].includes(event.key)) {
            return;
        }

        event.preventDefault();
        if (menu.hidden) {
            renderProductSuggestions(input);
        }

        const options = [...menu.querySelectorAll('[role="option"]')];
        if (options.length === 0) {
            return;
        }

        const activeIndex = options.findIndex(option => option.getAttribute('aria-selected') === 'true');
        const nextIndex = event.key === 'ArrowDown'
            ? (activeIndex + 1) % options.length
            : (activeIndex <= 0 ? options.length - 1 : activeIndex - 1);
        options.forEach((option, index) => option.setAttribute('aria-selected', String(index === nextIndex)));
        input.setAttribute('aria-activedescendant', options[nextIndex].id);
        options[nextIndex].scrollIntoView({ block: 'nearest' });
    }

    function closeProductSuggestions(input)
    {
        const menu = input.closest('.product-selector').querySelector('[role="listbox"]');
        menu.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
    }

    function repositionOpenProductSuggestions()
    {
        document.querySelectorAll('.product-selector input[aria-expanded="true"]')
            .forEach(positionProductSuggestions);
    }

    function setCatalogMockupPreview(row, product)
    {
        const productImages = row.querySelector('[data-order-product-images]');
        if (productImages) {
            productImages.replaceChildren();
            const productImageUrl = product?.image_urls?.[0];
            if (productImageUrl) {
                const image = document.createElement('img');
                image.src = productImageUrl;
                image.alt = `Foto produk ${product.name}`;
                image.loading = 'lazy';
                productImages.appendChild(image);
            }
            productImages.hidden = !productImageUrl;
        }

        const preview = row.querySelector('[data-catalog-mockup-preview]');
        if (!preview) {
            return;
        }

        preview.replaceChildren();

        const mockupUrls = (product?.mockup_urls ?? []).filter(Boolean);
        mockupUrls.forEach((mockupUrl, imageIndex) => {
            const image = document.createElement('img');
            image.className = 'product-catalog-photo';
            image.src = mockupUrl;
            image.alt = `Gambar 1 · Mockup PB ${product.name}`;
            preview.appendChild(image);

            if (imageIndex > 0) {
                image.dataset.additionalCatalogMockup = '';
                image.hidden = true;
            }
        });

        const factoryMockupUrl = product?.image_urls?.[1];
        if (factoryMockupUrl) {
            const factoryMockup = document.createElement('img');
            factoryMockup.className = 'product-catalog-photo';
            factoryMockup.src = factoryMockupUrl;
            factoryMockup.alt = `Gambar 2 · Mockup PF ${product.name}`;
            factoryMockup.loading = 'lazy';
            preview.appendChild(factoryMockup);
        }

        if (mockupUrls.length > 1) {
            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'btn order-mockup-gallery-toggle';
            toggle.dataset.catalogMockupToggle = '';
            toggle.setAttribute('aria-expanded', 'false');
            toggle.textContent = 'Gambar lain';
            preview.appendChild(toggle);
        }

        preview.hidden = mockupUrls.length === 0 && !factoryMockupUrl;
    }

    document.addEventListener('click', (event) => {
        const toggle = event.target.closest('[data-catalog-mockup-toggle]');
        if (!toggle) {
            return;
        }

        const preview = toggle.closest('[data-catalog-mockup-preview]');
        const isExpanded = toggle.getAttribute('aria-expanded') !== 'true';
        preview.querySelectorAll('[data-additional-catalog-mockup]').forEach(image => {
            image.hidden = !isExpanded;
        });
        toggle.setAttribute('aria-expanded', String(isExpanded));
        toggle.textContent = isExpanded ? 'Sembunyikan' : 'Gambar lain';
    });

    function updateStockSource(row, applyDefault = false)
    {
        if (!row) {
            return;
        }

        const sourceInput = row.querySelector('[name$="[source]"]');
        const stockOption = sourceInput?.querySelector('option[value="Stock"]');
        const stockStageControls = row.querySelector('[data-stock-stage-controls]');
        if (row.hasAttribute('data-existing-order-row')) {
            if (stockStageControls) {
                stockStageControls.hidden = sourceInput?.value !== 'Stock';
            }

            return;
        }

        const productId = row.querySelector('[name$="[product_id]"]')?.value;
        const product = catalogProducts.find(candidate => String(candidate.id) === String(productId));
        const stockStageInput = row.querySelector('[name$="[stock_stage]"]');
        const stockByStage = {
            raw: Number(product?.stock_bali_raw_quantity ?? 0) + Number(product?.stock_factory_raw_quantity ?? 0),
            finished: Number(product?.stock_bali_finished_quantity ?? 0) + Number(product?.stock_factory_finished_quantity ?? 0),
        };
        if (stockStageInput && !stockStageInput.dataset.userSelected) {
            stockStageInput.value = stockByStage.finished > 0 ? 'finished' : 'raw';
        }

        const selectedStage = stockStageInput?.value ?? 'finished';
        const stockQuantity = stockByStage[selectedStage] ?? 0;
        const canUseStock = product && product.has_factory_sale_price && stockQuantity > 0;
        const remainingStock = stockQuantity;

        const canUseRemainingStock = canUseStock && remainingStock > 0;

        if (stockOption) {
            stockOption.disabled = !canUseRemainingStock;
        }

        if (sourceInput?.value === 'Stock' && !canUseRemainingStock) {
            sourceInput.value = 'Order';
            delete sourceInput.dataset.userSelected;
        }

        if (sourceInput && applyDefault && !sourceInput.dataset.userSelected) {
            sourceInput.value = canUseRemainingStock ? 'Stock' : 'Order';
        }

        if (stockStageControls) {
            stockStageControls.hidden = sourceInput?.value !== 'Stock';
        }

        const sourceLabel = row.querySelector('[data-stock-source-label]');
        if (sourceLabel) {
            sourceLabel.textContent = sourceInput?.value === 'Stock'
                ? remainingStock === 0
                    ? `Stok ${selectedStage === 'raw' ? 'mentah' : 'finishing'} habis`
                    : `Tersedia ${remainingStock} unit · menunggu konfirmasi PF`
                : 'Order · Produksi PF';
        }
    }

    function refreshStockSources()
    {
        document.querySelectorAll('#product-container tr').forEach(row => {
            updateStockSource(row, true);
        });
    }

    function updateProductDetails(input, selectedCatalogProductId = null, selectedColor = null)
    {
        const row = input.closest('tr');
        const categoryInput = row.querySelector('.category-search');
        const categoryIdInput = row.querySelector('[name$="[category_id]"]');
        const productIdInput = row.querySelector('[name$="[product_id]"]');
        const skuInput = row.querySelector('[name$="[sku]"]');
        const dimensionsInput = row.querySelector('[name$="[dimensions]"]');
        const priceInput = row.querySelector('[name$="[price]"]');
        const colorInput = row.querySelector('[name$="[color]"]');
        const previouslySelectedCatalogId = productIdInput.value;
        const matchingCatalogProduct = catalogProducts.find(product =>
            selectedCatalogProductId === ''
                ? false
                : selectedCatalogProductId !== null
                ? String(product.id) === String(selectedCatalogProductId)
                : product.name.toLocaleLowerCase() === input.value.trim().toLocaleLowerCase()
        );
        const requestedColor = (selectedColor ?? colorInput.value).trim().toLocaleLowerCase();
        const matchingProduct = productOptions.find(product =>
            product.name.toLocaleLowerCase() === input.value.trim().toLocaleLowerCase()
            && (! requestedColor || (product.color ?? '').toLocaleLowerCase() === requestedColor)
        ) ?? productOptions.find(product =>
            product.name.toLocaleLowerCase() === input.value.trim().toLocaleLowerCase()
        );
        const previouslyAutofilledProduct = categoryInput.dataset.autofilledProduct;

        if (matchingCatalogProduct) {
            setCatalogMockupPreview(row, matchingCatalogProduct);
            productIdInput.value = matchingCatalogProduct.id;
            skuInput.value = matchingCatalogProduct.sku ?? '';
            categoryInput.value = matchingCatalogProduct.category_name ?? '';
            categoryInput.dataset.autofilledProduct = matchingCatalogProduct.name;
            categoryIdInput.value = matchingCatalogProduct.category_id ?? '';
            dimensionsInput.value = matchingCatalogProduct.dimensions || matchingProduct?.dimensions || '';
            priceInput.value = matchingCatalogProduct.price ?? '';
            formatPriceInput(priceInput, true);
            colorInput.value = selectedColor
                ?? (matchingCatalogProduct.colors.length === 1 ? matchingCatalogProduct.colors[0] : '');
        } else {
            setCatalogMockupPreview(row, null);
            productIdInput.value = '';
            if (previouslySelectedCatalogId !== '') {
                categoryInput.value = '';
                categoryIdInput.value = '';
                skuInput.value = '';
                dimensionsInput.value = '';
                priceInput.value = '';
                colorInput.value = '';
                delete categoryInput.dataset.autofilledProduct;
            }

            if (matchingProduct) {
                skuInput.value = matchingProduct.sku ?? '';
                categoryInput.value = matchingProduct.category_name ?? '';
                categoryInput.dataset.autofilledProduct = matchingProduct.name;
                categoryIdInput.value = matchingProduct.category_id ?? '';
                dimensionsInput.value = matchingProduct.dimensions ?? '';
            } else if (previouslyAutofilledProduct) {
                skuInput.value = '';
                categoryInput.value = '';
                categoryIdInput.value = '';
                dimensionsInput.value = '';
                delete categoryInput.dataset.autofilledProduct;
            }
        }

        if (previouslySelectedCatalogId !== (productIdInput.value ?? '')) {
            const sourceInput = row.querySelector('[name$="[source]"]');
            const stockStageInput = row.querySelector('[name$="[stock_stage]"]');
            delete sourceInput.dataset.userSelected;
            delete stockStageInput.dataset.userSelected;
        }

        refreshStockSources();
        calculateTotal();
    }

    function updateCatalogProductForColor(input)
    {
        const row = input.closest('tr');
        const productInput = row.querySelector('[name$="[product]"]');
        const productIdInput = row.querySelector('[name$="[product_id]"]');
        const dimensionsInput = row.querySelector('[name$="[dimensions]"]');
        const productName = productInput.value.trim().toLocaleLowerCase();
        const color = input.value.trim();
        const selectedProduct = catalogProducts.find(product =>
            String(product.id) === String(productIdInput.value)
            && product.name.toLocaleLowerCase() === productName
        );
        const fallbackDimensions = dimensionsInput.value.trim() || selectedProduct?.dimensions || '';

        if (!productName || !color) {
            return;
        }

        const matchingVariant = catalogProducts.find(product =>
            product.name.toLocaleLowerCase() === productName
            && product.colors.some(productColor =>
                productColor.toLocaleLowerCase() === color.toLocaleLowerCase()
            )
        );

        if (matchingVariant) {
            updateProductDetails(productInput, matchingVariant.id);
            if (!matchingVariant.dimensions) {
                dimensionsInput.value = fallbackDimensions;
            }
            input.value = color;
            return;
        }

        if (selectedProduct) {
            productIdInput.value = '';
            setCatalogMockupPreview(row, null);
        }
    }

    function setGuestSource(source)
    {
        const select = document.getElementById('guest-source-select');
        const customInput = document.getElementById('guest-source-custom');
        const knownSources = ['Gmaps', 'Instagram', 'Website', 'Lokal'];

        if (knownSources.includes(source)) {
            select.value = source;
            customInput.value = '';
        } else if (source) {
            select.value = '__custom';
            customInput.value = source;
        } else {
            select.value = '';
            customInput.value = '';
        }

        updateGuestSource();
    }

    function updateGuestSource()
    {
        const select = document.getElementById('guest-source-select');
        const customInput = document.getElementById('guest-source-custom');
        const isCustom = select.value === '__custom';

        customInput.hidden = !isCustom;
        customInput.disabled = !isCustom;
        customInput.required = isCustom;

        if (!isCustom) {
            customInput.value = '';
        }
    }

    function updateGuestPhone(input)
    {
        const normalizedValue = input.value.trim().toLocaleLowerCase();
        const matchingGuest = guests.find(guest => guest.name.toLocaleLowerCase() === normalizedValue);
        const guestWrapper = input.closest('.guest-wrapper');

        guestWrapper.querySelector('[name="guest_id"]').value = matchingGuest?.id ?? '';
        guestWrapper.querySelector('[name="guest_name"]').value = matchingGuest?.name ?? input.value.trim();
        const addressInput = input.closest('form').querySelector('[name="guest_address"]');
        addressInput.value = matchingGuest?.address ?? '';
        if (matchingGuest?.address) {
            addressInput.closest('details').open = true;
        }
        setGuestSource(matchingGuest?.guest_source ?? '');

        const phoneInput = input.closest('.row').querySelector('[name="phone"]');
        if (matchingGuest && !phoneInput.value) {
            phoneInput.value = matchingGuest.phones?.at(-1)?.phone ?? '';
        }
    }


    function openGuestModal(button)
    {
        activeGuestInput = button.closest('.guest-wrapper').querySelector('[name="guest_picker"]');
        document.getElementById('guestModal').style.display = 'flex';
        document.getElementById('new-guest-name').value = '';
        document.getElementById('guest-error').innerText = '';
        document.getElementById('new-guest-name').focus();
    }


    function closeGuestModal()
    {
        document.getElementById('guestModal').style.display = 'none';
    }


    async function saveGuest()
    {
        const name = document.getElementById('new-guest-name').value.trim();
        const errorBox = document.getElementById('guest-error');

        if (!name) {
            errorBox.innerText = 'Nama tamu wajib diisi.';
            return;
        }

        try {
            const response = await fetch('{{ route('guests.store') }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({ name: name })
            });

            const data = await response.json();

            if (!response.ok) {
                errorBox.innerText = data.errors?.name?.[0]
                    ?? data.errors?.phone?.[0]
                    ?? 'Gagal menambahkan tamu.';
                return;
            }

            const guest = data.guest;
            const exists = guests.some(existingGuest => existingGuest.id === guest.id);

            if (!exists) {
                guests.push(guest);
            }

            const optionExists = Array.from(document.getElementById('guest-options').options)
                .some(option => option.value.toLocaleLowerCase() === guest.name.toLocaleLowerCase());

            if (!optionExists) {
                const option = document.createElement('option');
                option.value = guest.name;
                document.getElementById('guest-options').appendChild(option);
            }

            if (activeGuestInput) {
                activeGuestInput.value = guest.name;
                activeGuestInput.closest('.guest-wrapper').querySelector('[name="guest_id"]').value = guest.id;
                activeGuestInput.closest('.guest-wrapper').querySelector('[name="guest_name"]').value = guest.name;
                const addressInput = activeGuestInput.closest('form').querySelector('[name="guest_address"]');
                addressInput.value = guest.address ?? '';
                if (guest.address) {
                    addressInput.closest('details').open = true;
                }
            }

            setGuestSource('');
            closeGuestModal();
        } catch (error) {
            console.error(error);
            errorBox.innerText = 'Terjadi kesalahan server.';
        }
    }


    function openCategoryModal(button)
    {
        activeCategoryInput =
            button
                .closest('.category-wrapper')
                .querySelector('.category-search');


        document.getElementById('categoryModal').style.display =
            'flex';


        document.getElementById('new-category-name').value = '';

        document.getElementById('category-error').innerText = '';

        document
            .getElementById('new-category-name')
            .focus();
    }


    function closeCategoryModal()
    {
        document.getElementById('categoryModal').style.display =
            'none';
    }


    function openColorModal(button)
    {
        activeColorInput = button
            .closest('.category-wrapper')
            .querySelector('.color-search');

        document.getElementById('colorModal').style.display = 'flex';
        document.getElementById('new-color-name').value = '';
        document.getElementById('color-error').innerText = '';
        document.getElementById('new-color-name').focus();
    }


    function closeColorModal()
    {
        document.getElementById('colorModal').style.display = 'none';
    }


    async function saveColor()
    {
        const name = document.getElementById('new-color-name').value.trim();
        const errorBox = document.getElementById('color-error');

        if (!name) {
            errorBox.innerText = 'Nama warna wajib diisi.';
            return;
        }

        try {
            const response = await fetch('{{ route('colors.store') }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({ name: name })
            });

            const data = await response.json();

            if (!response.ok) {
                errorBox.innerText = data.errors?.name?.[0]
                    ?? 'Gagal menambahkan warna.';
                return;
            }

            const option = document.createElement('option');
            option.value = data.color.name;
            document.getElementById('color-options').appendChild(option);

            if (activeColorInput) {
                activeColorInput.value = data.color.name;
            }

            closeColorModal();
        } catch (error) {
            console.error(error);
            errorBox.innerText = 'Terjadi kesalahan server.';
        }
    }


    async function saveCategory()
    {
        const name =
            document
                .getElementById('new-category-name')
                .value
                .trim();

        const errorBox = document.getElementById('category-error');

        if (!name) {
            errorBox.innerText = 'Category name wajib diisi.';
            return;
        }

        try {
            const response = await fetch('{{ route('categories.store') }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({ name: name })
            });

            const data = await response.json();

            if (!response.ok) {
                errorBox.innerText = data.errors?.name?.[0]
                    ?? 'Gagal menambahkan category.';
                return;
            }

            const category = data.category;
            categories.push(category);

            if (activeCategoryInput) {
                activeCategoryInput.value = category.name;
                updateCategoryId(activeCategoryInput);
            }
            closeCategoryModal();
        } catch (error) {
            console.error(error);
            errorBox.innerText = 'Terjadi kesalahan server.';
        }
    }


    document.querySelectorAll('[name*="[price]"]').forEach(input => {
        formatPriceInput(input, true);
    });

    productIndex = document.querySelectorAll('#product-container tr').length;
    calculateTotal();

    window.addEventListener('scroll', repositionOpenProductSuggestions, true);
    window.addEventListener('resize', repositionOpenProductSuggestions);

</script>

@endsection
