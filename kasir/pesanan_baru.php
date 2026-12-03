<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
wajib_role(['kasir']);
$user = current_user();
$pdo = db();
$menus = data_menus($pdo);
$tables = data_tables($pdo);
$categories = data_categories($pdo);
$topbarStats = data_dashboard($pdo, 'kasir', (int)$user['id']);
$activeMenu = 'bills';
$pageTitle = 'Pesan & Bayar';
$pageSubtitle = 'Pilih meja dan menu, terima pembayaran, lalu kirim pesanan ke dapur.';
$qrisImage = trim((string)(cafe_settings($pdo)['qris_image'] ?? ''));
$menuJson = json_encode($menus, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT);
$pageScript = <<<'JS'
<script>
(function(){
  const menuData = __MENU_JSON__;
  let cart = [];
  let selectedTable = null;
  let orderType = 'dine_in';
  const money = (value) => Cafe.money(value);
  const esc = (value) => Cafe.escape(value);
  const menuById = (id) => menuData.find((item) => Number(item.id) === Number(id));
  const tablePicker = document.getElementById('tablePicker');
  const cartItems = document.getElementById('cartItems');
  const cartCount = document.getElementById('cartCount');
  const cartTotal = document.getElementById('cartTotal');
  const paidInput = document.getElementById('paidAmount');
  const changeAmount = document.getElementById('changeAmount');
  const cashBox = document.getElementById('cashBox');
  const qrisPreview = document.getElementById('qrisPreview');
  const checkout = document.getElementById('checkoutButton');
  const orderNote = document.getElementById('orderNote');
  const customerInput = document.getElementById('customerName');
  const cartAlert = document.getElementById('cartAlert');

  function currentTotal(){
    return cart.reduce((sum,item)=>{const menu=menuById(item.menu_id);return sum+Number(menu?menu.harga:0)*Number(item.qty||0);},0);
  }
  function selectedMethod(){
    return document.querySelector('input[name="metode"]:checked')?.value || 'tunai';
  }
  function updateChange(){
    const total = currentTotal();
    const paid = Number(paidInput?.value || 0);
    if(changeAmount) changeAmount.textContent = money(Math.max(0, paid - total));
  }
  function updateTableVisibility(){
    const dineIn = document.querySelector('input[name="tipe_pesanan"][value="dine_in"]');
    if (tablePicker) tablePicker.classList.toggle('hidden', !dineIn || !dineIn.checked);
  }
  function setTable(id){
    selectedTable = Number(id) || null;
    document.querySelectorAll('[data-table-id]').forEach((card)=>card.classList.toggle('selected',Number(card.dataset.tableId)===selectedTable));
  }
  document.querySelectorAll('[data-table-id]').forEach((card)=>card.addEventListener('click',()=>{ if(!card.disabled) setTable(card.dataset.tableId); }));
  document.querySelectorAll('input[name="tipe_pesanan"]').forEach((input)=>input.addEventListener('change',()=>{
    orderType=input.value;
    if(input.value==='takeaway') selectedTable=null;
    updateTableVisibility(); renderCart();
  }));
  updateTableVisibility();

  function syncPaymentMethod(){
    const metode = selectedMethod();
    if(cashBox) cashBox.hidden = metode !== 'tunai';
    if(qrisPreview) qrisPreview.hidden = metode !== 'qris';
    if(metode !== 'tunai' && paidInput){ paidInput.value = currentTotal(); }
    updateChange();
  }
  document.querySelectorAll('input[name="metode"]').forEach((input)=>input.addEventListener('change',syncPaymentMethod));
  syncPaymentMethod();

  function addItem(id){
    const menu=menuById(id); if(!menu || !Number(menu.is_tersedia)) return;
    const existing=cart.find((item)=>Number(item.menu_id)===Number(id));
    if(existing) existing.qty=Math.min(99,Number(existing.qty||0)+1);
    else cart.push({menu_id:Number(id),qty:1,catatan_item:''});
    renderCart();
  }
  function changeQty(id,delta){
    const item=cart.find((row)=>Number(row.menu_id)===Number(id)); if(!item)return;
    item.qty=Math.max(0,Math.min(99,Number(item.qty||0)+delta));
    if(item.qty===0) cart=cart.filter((row)=>Number(row.menu_id)!==Number(id));
    renderCart();
  }
  function renderCart(){
    if(!cartItems)return;
    const count=cart.reduce((sum,item)=>sum+Number(item.qty||0),0);
    const total=currentTotal();
    if(cartCount)cartCount.textContent=count;
    if(cartTotal)cartTotal.textContent=money(total);
    if(selectedMethod() !== 'tunai' && paidInput) paidInput.value = total;
    updateChange();
    if(!cart.length){
      cartItems.innerHTML='<div class="cart-empty"><div class="cart-empty-icon">'+iconFallback('receipt')+'</div><strong>Keranjang masih kosong</strong><p>Klik menu di sebelah untuk menambahkan item.</p></div>';
      return;
    }
    cartItems.innerHTML=cart.map((item)=>{
      const menu=menuById(item.menu_id);if(!menu)return '';
      return '<div class="cart-item"><img class="cart-item-thumb" src="'+esc(menu.foto?Cafe.api(menu.foto):'')+'" alt=""><div class="cart-item-copy"><strong>'+esc(menu.nama)+'</strong><small>'+money(menu.harga)+' / item</small><div class="qty-control"><button type="button" data-qty-minus="'+menu.id+'">&minus;</button><span>'+item.qty+'</span><button type="button" data-qty-plus="'+menu.id+'">+</button></div><input class="form-control cart-item-note" data-note-id="'+menu.id+'" value="'+esc(item.catatan_item||'')+'" placeholder="Catatan item (opsional)"></div><strong class="cart-item-price">'+money(menu.harga*item.qty)+'</strong></div>';
    }).join('');
    document.querySelectorAll('[data-qty-minus]').forEach((b)=>b.addEventListener('click',()=>changeQty(b.dataset.qtyMinus,-1)));
    document.querySelectorAll('[data-qty-plus]').forEach((b)=>b.addEventListener('click',()=>changeQty(b.dataset.qtyPlus,1)));
    document.querySelectorAll('[data-note-id]').forEach((input)=>input.addEventListener('input',()=>{const item=cart.find((row)=>Number(row.menu_id)===Number(input.dataset.noteId));if(item)item.catatan_item=input.value;}));
  }
  function iconFallback(){return '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><path d="M5 3h14v18l-3-2-4 2-4-2-3 2V3Z"/><path d="M8 8h8M8 12h8M8 16h4"/></svg>';}
  document.querySelectorAll('[data-menu-id]').forEach((card)=>card.addEventListener('click',(event)=>{if(event.target.closest('.menu-add')||event.target.closest('button'))return;addItem(card.dataset.menuId);}));
  document.querySelectorAll('.menu-add').forEach((button)=>button.addEventListener('click',(event)=>{event.stopPropagation();addItem(button.dataset.menuId);}));
  document.querySelectorAll('[data-category]').forEach((tab)=>tab.addEventListener('click',()=>{document.querySelectorAll('[data-category]').forEach((item)=>item.classList.remove('active'));tab.classList.add('active');const category=tab.dataset.category;document.querySelectorAll('[data-menu-id]').forEach((card)=>card.hidden=category!=='all'&&card.dataset.category!==category);}));
  const search=document.getElementById('menuSearch'); if(search) search.addEventListener('input',()=>{const query=search.value.toLowerCase().trim();document.querySelectorAll('[data-menu-id]').forEach((card)=>card.hidden=query? !card.textContent.toLowerCase().includes(query):false);});
  renderCart();

  function clearCartError(){ if(cartAlert){cartAlert.textContent='';cartAlert.hidden=true;} customerInput?.classList.remove('is-invalid'); }
  function showCartError(message,focusTarget){
    if(cartAlert){cartAlert.textContent=message;cartAlert.hidden=false;}
    Cafe.notify(message,'danger');
    if(focusTarget){focusTarget.classList.add('is-invalid');focusTarget.focus();focusTarget.scrollIntoView({block:'center',behavior:'smooth'});}
  }
  customerInput?.addEventListener('input',clearCartError);

  document.querySelectorAll('[data-quick-set]').forEach((button)=>button.addEventListener('click',()=>{
    if(paidInput){ paidInput.value = button.dataset.quickSet === 'total' ? currentTotal() : button.dataset.quickSet; updateChange(); }
  }));

  checkout?.addEventListener('click',async()=>{
    clearCartError();
    if(!cart.length){showCartError('Keranjang masih kosong. Klik menu di sebelah untuk menambahkan item.');return;}
    const pelanggan=(customerInput?.value||'').trim();
    if(!pelanggan){showCartError('Nama pelanggan wajib diisi sebelum menyimpan pesanan.',customerInput);return;}
    if(orderType==='dine_in'&&!selectedTable){
      showCartError('Pilih nomor meja terlebih dahulu (bagian "Pilih meja" di atas).');
      tablePicker?.scrollIntoView({block:'center',behavior:'smooth'});
      tablePicker?.classList.add('needs-attention');
      window.setTimeout(()=>tablePicker?.classList.remove('needs-attention'),2400);
      return;
    }
    const metode = selectedMethod();
    const total = currentTotal();
    let paid = metode === 'tunai' ? Number(paidInput?.value || 0) : total;
    if(metode === 'tunai' && paid < total){ showCartError('Uang tunai yang diterima masih kurang dari total pesanan.', paidInput); return; }
    tablePicker?.classList.remove('needs-attention');
    checkout.disabled=true;checkout.innerHTML='<span class="loading-spinner"></span> Memproses...';
    const params=new URLSearchParams();
    params.append('csrf_token',Cafe.csrf);
    params.append('items',JSON.stringify(cart));
    params.append('tipe_pesanan',orderType);
    params.append('meja_id',selectedTable||'');
    params.append('catatan',orderNote?.value||'');
    params.append('nama_pelanggan',pelanggan);
    params.append('metode',metode);
    params.append('jumlah_bayar',String(paid));
    try{
      const result=await Cafe.request(Cafe.api('api/simpan_pesanan.php'),{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:params.toString()});
      Cafe.notify(result.message||'Pesanan tersimpan.','success');
      setTimeout(()=>{window.location.href=result.redirect||Cafe.api('kasir/transaksi.php');},500);
    }catch(error){
      checkout.disabled=false;
      checkout.innerHTML='Bayar &amp; kirim ke dapur';
      if(/kedaluwarsa/i.test(error.message)){
        if(cartAlert){cartAlert.textContent='Sesi halaman sudah lama. Muat ulang halaman lalu simpan ulang pesanan ini.';cartAlert.hidden=false;}
      }else if(/nama pelanggan/i.test(error.message)){
        showCartError(error.message,customerInput);
      }else if(/meja/i.test(error.message)){
        showCartError(error.message);
      }else if(/tunai|uang/i.test(error.message)){
        showCartError(error.message, paidInput);
      }else{
        if(cartAlert){cartAlert.textContent=error.message;cartAlert.hidden=false;}
        Cafe.notify(error.message,'danger');
      }
    }
  });
}());
</script>
JS;
$pageScript = str_replace('__MENU_JSON__', $menuJson, $pageScript);
require __DIR__ . '/../layout/header.php';
?>
<div class="page-heading"><div class="page-heading-copy"><span class="eyebrow">Kasir &middot; Pesan &amp; bayar</span><h1 class="page-title">Pesan &amp; Bayar</h1><p class="page-subtitle"><?= e($pageSubtitle) ?></p></div><div class="page-actions"><a class="btn btn-ghost" href="<?= e(url('kasir/daftar_tagihan.php')) ?>"><?= icon('receipt') ?> Pesanan hari ini</a><span class="demo-tag"><?= icon('wallet') ?> Bayar di awal</span></div></div>
<div class="order-layout">
  <div class="catalog-panel">
    <section class="card table-picker"><div class="table-picker-head"><div><strong><?= icon('table') ?> Pilih meja</strong><small>Meja terisi tidak dapat dipilih sampai pesanan sebelumnya selesai</small></div><span class="badge badge-ready"><?= count(array_filter($tables, static fn(array $table): bool => $table['status'] === 'tersedia')) ?> tersedia</span></div><div class="table-grid" id="tablePicker"><?php foreach ($tables as $table): ?><button type="button" class="table-card <?= $table['status'] === 'terisi' ? 'occupied' : '' ?>" data-table-id="<?= (int)$table['id'] ?>" <?= $table['status'] === 'terisi' ? 'disabled' : '' ?>><span><?= e($table['nomor']) ?></span><small><?= $table['status'] === 'terisi' ? 'Terisi' : 'Tersedia' ?></small></button><?php endforeach; ?><?php if (!$tables): ?><p class="muted">Belum ada meja. Tambahkan melalui database.</p><?php endif; ?></div></section>
    <div class="catalog-toolbar"><div class="category-tabs"><button class="category-tab active" type="button" data-category="all">Semua</button><?php foreach ($categories as $category): ?><button class="category-tab" type="button" data-category="<?= (int)$category['id'] ?>"><?= e($category['nama']) ?></button><?php endforeach; ?></div><div class="catalog-search search-box"><?= icon('search') ?><input class="form-control" id="menuSearch" type="search" placeholder="Cari menu..."></div></div>
    <div class="catalog-grid">
      <?php foreach ($menus as $menu): ?><article class="menu-card" data-menu-id="<?= (int)$menu['id'] ?>" data-category="<?= (int)$menu['kategori_id'] ?>" data-menu="<?= json_attr($menu) ?>"><div class="menu-image"><img src="<?= e(image_url($menu['foto'])) ?>" alt="<?= e($menu['nama']) ?>"><span class="menu-type-badge <?= $menu['tipe'] === 'umkm' ? 'umkm' : '' ?>"><?= $menu['tipe'] === 'umkm' ? 'UMKM' : 'CAFE' ?></span><button class="menu-add" type="button" data-menu-id="<?= (int)$menu['id'] ?>" aria-label="Tambah <?= e($menu['nama']) ?>"><?= icon('plus') ?></button></div><div class="menu-info"><div class="menu-name-row"><span class="menu-name"><?= e($menu['nama']) ?></span><span class="menu-stock"><?= (int)$menu['stok'] ?> pcs</span></div><p class="menu-description"><?= e($menu['deskripsi'] ?? '') ?></p><div class="menu-price"><?= e(money($menu['harga'])) ?></div></div></article><?php endforeach; ?>
      <?php if (!$menus): ?><div class="empty-state"><strong>Katalog kosong</strong><p>Tambahkan menu terlebih dahulu.</p></div><?php endif; ?>
    </div>
  </div>
  <aside class="card cart-panel">
    <div class="cart-header"><div><h3>Keranjang</h3><p>Pesanan untuk #<?= e((string)date('Ymd')) ?></p></div><span class="cart-count" id="cartCount">0</span></div>
    <div class="cart-customer"><label class="customer-field-label" for="customerName"><?= icon('user') ?> Nama pelanggan</label><input class="form-control" id="customerName" type="text" maxlength="80" autocomplete="off" placeholder="Wajib diisi, mis. Bu Sari"><small class="customer-field-hint">Ditampilkan ke dapur dan pelayan agar pesanan tidak tertukar.</small></div>
    <div class="cart-body" id="cartItems"></div>
    <div class="cart-footer">
      <textarea class="form-control cart-note" id="orderNote" placeholder="Catatan umum untuk dapur (opsional)"></textarea>
      <div class="order-type-row"><span class="order-type-label">Jenis pesanan</span><label class="radio-pill"><input type="radio" name="tipe_pesanan" value="dine_in" checked><span>Dine in</span></label><label class="radio-pill"><input type="radio" name="tipe_pesanan" value="takeaway"><span>Takeaway</span></label></div>
      <div class="payment-block">
        <div class="order-type-row"><span class="order-type-label">Metode bayar</span><label class="radio-pill"><input type="radio" name="metode" value="tunai" checked><span>Tunai</span></label><label class="radio-pill"><input type="radio" name="metode" value="qris"><span>QRIS</span></label><label class="radio-pill"><input type="radio" name="metode" value="transfer"><span>Transfer</span></label></div>
        <div id="cashBox" class="cash-box">
          <label class="form-label" for="paidAmount">Uang diterima</label>
          <div class="cash-input-row"><input class="form-control" id="paidAmount" type="number" min="0" step="500" inputmode="numeric" placeholder="0"><button class="btn btn-ghost btn-sm" type="button" data-quick-set="total">Uang pas</button></div>
          <div class="cash-quick"><button type="button" data-quick-set="50000">50rb</button><button type="button" data-quick-set="100000">100rb</button><button type="button" data-quick-set="150000">150rb</button><button type="button" data-quick-set="200000">200rb</button></div>
          <div class="cash-change">Kembalian <strong id="changeAmount">Rp0</strong></div>
        </div>
        <div id="qrisPreview" class="qris-preview" hidden>
          <?php if ($qrisImage !== ''): ?>
            <img src="<?= e(image_url($qrisImage)) ?>" alt="Kode QRIS cafe">
            <div class="qris-preview-copy"><strong>Tunjukkan kode ini ke pelanggan</strong><small>Pembayaran QRIS dicatat otomatis ke shift kasir.</small></div>
          <?php else: ?>
            <div class="qris-empty"><?= icon('alert') ?><span>Belum ada gambar QRIS. Hubungi Owner untuk mengunggahnya di Pengaturan Cafe.</span></div>
          <?php endif; ?>
        </div>
      </div>
      <div class="cart-total"><span>Total pesanan</span><strong id="cartTotal">Rp0</strong></div>
      <div class="cart-alert" id="cartAlert" hidden></div>
      <button class="btn btn-primary cart-submit" id="checkoutButton" type="button">Bayar &amp; kirim ke dapur <?= icon('arrow-right') ?></button>
    </div>
  </aside>
</div>
<?php require __DIR__ . '/../layout/footer.php'; ?>
