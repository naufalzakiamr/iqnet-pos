import { useCallback, useEffect, useState } from 'react'
import './App.css'

const blankData = { products: [], brands: [], suppliers: [], transactions: [], movements: [], users: [], product_imports: [], transaction_imports: [], payment_imports: [], summary: {} }
const menuPages = {
  purchase: ['purchase', 'purchases'],
  sales: ['sales', 'salesHistory'],
  inventory: ['products', 'brands', 'stock', 'movements'],
}
const renderDate = new Date()
const appYear = renderDate.getFullYear()
let csrfToken = ''
const money = (value) => new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(value) || 0)
const dateLabel = (value) => value ? new Intl.DateTimeFormat('id-ID', { day: '2-digit', month: 'short', year: 'numeric' }).format(new Date(`${String(value).slice(0, 10)}T00:00:00`)) : '—'
const timeLabel = (value) => new Date(value).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })
const today = () => new Date().toISOString().slice(0, 10)
const makeInvoice = (type) => `${type === 'purchase' ? 'INV-B' : 'INV-J'}-${new Date().toISOString().slice(2, 10).replaceAll('-', '')}-${Math.floor(1000 + Math.random() * 9000)}`

const iconPaths = {
  grid: <><rect x="3" y="3" width="7" height="7" rx="1" /><rect x="14" y="3" width="7" height="7" rx="1" /><rect x="3" y="14" width="7" height="7" rx="1" /><rect x="14" y="14" width="7" height="7" rx="1" /></>,
  bag: <><path d="M5 8h14l1 13H4L5 8Z" /><path d="M9 8V6a3 3 0 0 1 6 0v2" /></>,
  cart: <><circle cx="9" cy="20" r="1" /><circle cx="19" cy="20" r="1" /><path d="M2 3h2l2.4 12.2a2 2 0 0 0 2 1.6h9.8a2 2 0 0 0 2-1.6L22 8H5" /></>,
  box: <><path d="m12 3 9 5-9 5-9-5 9-5Z" /><path d="m3 8 9 5 9-5M3 8v9l9 5 9-5V8M12 13v9" /></>,
  shoe: <><path d="m3 15 5-1 3-6 3 2 2 4 4 1a2 2 0 0 1 1 2v1H4a2 2 0 0 1-1-3Z" /><path d="M3 16h18m-9-5 2 1" /></>,
  tag: <><path d="M20 13 13 20 3 10V4h6l11 9Z" /><circle cx="7.5" cy="7.5" r=".7" /></>,
  users: <><path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2" /><circle cx="10" cy="7" r="4" /><path d="M20 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8" /></>,
  search: <><circle cx="11" cy="11" r="7" /><path d="m20 20-4-4" /></>,
  bell: <><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9" /><path d="M10 21h4" /></>,
  plus: <><path d="M12 5v14M5 12h14" /></>,
  arrow: <><path d="M5 12h14M13 6l6 6-6 6" /></>,
  down: <path d="m7 10 5 5 5-5" />,
  up: <path d="m7 14 5-5 5 5" />,
  trend: <><path d="m3 17 6-6 4 4 8-8" /><path d="M15 7h6v6" /></>,
  clock: <><circle cx="12" cy="12" r="9" /><path d="M12 7v5l3 2" /></>,
  alert: <><path d="m10.3 3.9-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.7-3.1l-8-14a2 2 0 0 0-3.4 0Z" /><path d="M12 9v4m0 4h.01" /></>,
  printer: <><path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" /><path d="M6 14h12v8H6z" /></>,
  close: <><path d="m18 6-12 12M6 6l12 12" /></>,
  logout: <><path d="M10 17l5-5-5-5M15 12H3" /><path d="M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7" /></>,
  menu: <><path d="M4 6h16M4 12h16M4 18h16" /></>,
  filter: <><path d="M4 7h16M7 12h10m-7 5h4" /></>,
  edit: <><path d="m15 5 4 4M4 20l4-.8L19 8a2.1 2.1 0 0 0-3-3L5 16l-1 4Z" /></>,
  trash: <><path d="M3 6h18M8 6V4h8v2m3 0-1 14H6L5 6m4 4v6m6-6v6" /></>,
  upload: <><path d="M12 16V4m-5 5 5-5 5 5" /><path d="M4 16v4h16v-4" /></>,
  check: <path d="m5 12 4 4L19 6" />,
}

function Icon({ name, size = 19 }) {
  return <svg aria-hidden="true" width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round">{iconPaths[name] || iconPaths.box}</svg>
}

async function request(path, options = {}) {
  const isFormData = options.body instanceof FormData
  const response = await fetch(`/api${path}`, {
    credentials: 'include',
    headers: {
      Accept: 'application/json',
      ...(!isFormData ? { 'Content-Type': 'application/json' } : {}),
      ...(options.method && options.method !== 'GET' ? { 'X-CSRF-TOKEN': csrfToken } : {}),
      ...options.headers,
    },
    ...options,
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) {
    const message = payload.message || Object.values(payload.errors || {}).flat()[0] || 'Permintaan tidak dapat diproses.'
    throw new Error(message)
  }
  return payload
}

async function updateCsrfToken() {
  const result = await request('/csrf-token')
  csrfToken = result.token
}

function App() {
  const [user, setUser] = useState(null)
  const [data, setData] = useState(blankData)
  const [page, setPage] = useState('dashboard')
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [toast, setToast] = useState('')
  const [modal, setModal] = useState(null)
  const [query, setQuery] = useState('')
  const [mobileNav, setMobileNav] = useState(false)
  const [expandedMenu, setExpandedMenu] = useState(null)
  const [login, setLogin] = useState({ email: '', password: '' })

  const notify = useCallback((message) => {
    setToast(message)
    window.setTimeout(() => setToast(''), 3500)
  }, [])

  const refresh = useCallback(async () => {
    const result = await request('/bootstrap')
    setUser(result.user)
    setData({ ...blankData, ...result })
    return result
  }, [])

  const navigate = (nextPage) => {
    setPage(nextPage)
    const activeGroup = Object.entries(menuPages).find(([, pages]) => pages.includes(nextPage))?.[0] || null
    setExpandedMenu(activeGroup)
  }

  useEffect(() => {
    let active = true
    updateCsrfToken().then(() => request('/bootstrap')).then((result) => {
      if (active) {
        setUser(result.user)
        setData({ ...blankData, ...result })
      }
    }).catch(() => {
      if (active) setUser(null)
    }).finally(() => {
      if (active) setLoading(false)
    })
    return () => { active = false }
  }, [refresh])

  const act = async (operation, successMessage) => {
    setBusy(true)
    try {
      await operation()
      await refresh()
      if (successMessage) notify(successMessage)
      setModal(null)
      return true
    } catch (error) {
      notify(error.message)
      return false
    } finally {
      setBusy(false)
    }
  }

  const importProducts = async (formData) => {
    setBusy(true)
    try {
      const result = await request('/products/import', { method: 'POST', body: formData })
      await refresh()
      notify(`Impor selesai: ${result.import.created_count} barang baru, ${result.import.updated_count} barang diperbarui.`)
      setModal(null)
    } catch (error) {
      notify(error.message)
    } finally {
      setBusy(false)
    }
  }

  const previewTransactions = async (formData) => {
    setBusy(true)
    try {
      return await request('/transactions/import/preview', { method: 'POST', body: formData })
    } catch (error) {
      notify(error.message)
      return null
    } finally {
      setBusy(false)
    }
  }

  const importTransactions = async (formData) => {
    setBusy(true)
    try {
      const result = await request('/transactions/import', { method: 'POST', body: formData })
      await refresh()
      notify(`${result.import.transactions_count} transaksi berhasil diimpor. Stok tidak berubah.`)
      setModal(null)
    } catch (error) {
      notify(error.message)
    } finally {
      setBusy(false)
    }
  }

  const previewPayments = async (formData) => {
    setBusy(true)
    try {
      return await request('/payments/import/preview', { method: 'POST', body: formData })
    } catch (error) {
      notify(error.message)
      return null
    } finally {
      setBusy(false)
    }
  }

  const importPayments = async (formData) => {
    setBusy(true)
    try {
      const result = await request('/payments/import', { method: 'POST', body: formData })
      await refresh()
      notify(`${result.import.payments_count} pembayaran berhasil diimpor.`)
      setModal(null)
    } catch (error) {
      notify(error.message)
    } finally {
      setBusy(false)
    }
  }

  const doLogin = async (event) => {
    event.preventDefault()
    setBusy(true)
    try {
      await updateCsrfToken()
      await request('/login', { method: 'POST', body: JSON.stringify(login) })
      await refresh()
      await updateCsrfToken()
      notify('Selamat datang kembali.')
    } catch (error) {
      notify(error.message)
    } finally {
      setBusy(false)
    }
  }

  const doLogout = async () => {
    setBusy(true)
    try {
      await request('/logout', { method: 'POST' })
      await updateCsrfToken()
      setUser(null)
      navigate('dashboard')
      notify('Anda telah keluar.')
    } catch (error) {
      notify(error.message)
    } finally {
      setBusy(false)
    }
  }

  if (loading) return <div className="loading-screen"><div className="loading-mark">s</div><span>Menyiapkan toko Anda...</span></div>
  if (!user) return <LoginScreen login={login} setLogin={setLogin} submit={doLogin} busy={busy} toast={toast} />

  const isSuperAdmin = user.role === 'super_admin'
  if (!isSuperAdmin) {
    return <AdminSalesDashboard
      user={user}
      data={data}
      busy={busy}
      toast={toast}
      onLogout={doLogout}
      onSubmit={(payload) => act(
        () => request('/transactions', { method: 'POST', body: JSON.stringify(payload) }),
        'Penjualan berhasil disimpan.',
      )}
    />
  }

  const toggleMenu = (group, defaultPage) => {
    if (expandedMenu === group) {
      setExpandedMenu(null)
      return
    }

    navigate(menuPages[group].includes(page) ? page : defaultPage)
  }

  const pageTitle = {
    dashboard: ['Dashboard', 'Pantau performa toko Anda hari ini.'],
    purchase: ['Tambah Pembelian', 'Catat barang masuk dari supplier.'],
    sales: ['Tambah Penjualan', 'Buat transaksi penjualan baru.'],
    purchases: ['Riwayat Pembelian', 'Kelola dan pantau seluruh transaksi pembelian.'],
    salesHistory: ['Riwayat Penjualan', 'Kelola dan pantau seluruh transaksi penjualan.'],
    products: ['Data Barang', 'Kelola katalog dan informasi barang toko.'],
    brands: ['Data Brand', 'Kelola brand yang tersedia di toko Anda.'],
    stock: ['Stok Barang', 'Pantau dan sesuaikan persediaan barang.'],
    movements: ['Riwayat Stok', 'Lihat seluruh perubahan stok barang.'],
    users: ['Manajemen User', 'Atur akses dan akun pengguna toko.'],
  }[page] || ['Dashboard', 'Pantau performa toko Anda hari ini.']
  const purchaseNavigation = isSuperAdmin
    ? [['Tambah Pembelian', 'purchase'], ['Riwayat Pembelian', 'purchases']]
    : [['Riwayat Pembelian', 'purchases']]

  return (
    <div className="app-shell">
      {mobileNav && <button aria-label="Tutup menu" className="nav-scrim" onClick={() => setMobileNav(false)} />}
      <aside className={`sidebar ${mobileNav ? 'sidebar-open' : ''}`}>
        <div className="brand-lockup"><div className="brand-mark">I<span>.</span></div><div><strong>IQNET<span>SPORT</span></strong><small>SPORTS STORE POS</small></div><button className="mobile-close" onClick={() => setMobileNav(false)} aria-label="Tutup menu"><Icon name="close" /></button></div>
        <div className="store-switch"><div className="store-avatar">I</div><div><strong>IQNETSPORT</strong><small>Toko sepatu</small></div><Icon name="down" size={16} /></div>
        <nav className="side-nav">
          <p className="nav-caption">MENU UTAMA</p>
          <NavItem icon="grid" label="Dashboard" active={page === 'dashboard'} onClick={() => { navigate('dashboard'); setMobileNav(false) }} />
          <NavItem icon="bag" label="Pembelian" active={menuPages.purchase.includes(page)} expanded={expandedMenu === 'purchase'} onClick={() => toggleMenu('purchase', isSuperAdmin ? 'purchase' : 'purchases')} />
          {expandedMenu === 'purchase' && <SubNav items={purchaseNavigation} page={page} setPage={navigate} />}
          <NavItem icon="cart" label="Penjualan" active={menuPages.sales.includes(page)} expanded={expandedMenu === 'sales'} onClick={() => toggleMenu('sales', 'sales')} />
          {expandedMenu === 'sales' && <SubNav items={[['Tambah Penjualan', 'sales'], ['Riwayat Penjualan', 'salesHistory']]} page={page} setPage={navigate} />}
          <NavItem icon="box" label="Inventory" active={menuPages.inventory.includes(page)} expanded={expandedMenu === 'inventory'} onClick={() => toggleMenu('inventory', page === 'stock' ? 'products' : 'stock')} />
          {expandedMenu === 'inventory' && <SubNav items={[['Data Barang', 'products'], ['Data Brand', 'brands'], ['Stok Barang', 'stock'], ['Riwayat Stok', 'movements']]} page={page} setPage={navigate} />}
          {isSuperAdmin && <><p className="nav-caption nav-caption-spaced">PENGATURAN</p><NavItem icon="users" label="Manajemen User" active={page === 'users'} onClick={() => { navigate('users'); setMobileNav(false) }} /></>}
        </nav>
        <div className="sidebar-bottom"><div className="help-card"><div className="help-icon">?</div><strong>Butuh bantuan?</strong><span>Tim kami siap membantu Anda.</span><button onClick={() => notify('Hubungi tim dukungan IQNETSPORT.')}>Hubungi support <Icon name="arrow" size={14} /></button></div><button className="logout-button" onClick={doLogout}><Icon name="logout" /><span>Keluar</span></button></div>
      </aside>

      <main className="main-area">
        <header className="topbar"><button className="hamburger" aria-label="Buka menu" onClick={() => setMobileNav(true)}><Icon name="menu" /></button><div className="breadcrumbs"><span>IQNETSPORT</span><b>/</b><strong>{pageTitle[0]}</strong></div><div className="topbar-actions"><div className="top-search"><Icon name="search" size={17} /><input placeholder="Cari apa saja..." value={query} onChange={(event) => setQuery(event.target.value)} /><kbd>⌘ K</kbd></div><button className="icon-button notification-button" aria-label="Notifikasi" onClick={() => navigate('stock')}><Icon name="bell" /><i /></button><div className="top-divider" /><button className="profile-button" onClick={() => notify(`${user.name} · ${isSuperAdmin ? 'Super Admin' : 'User Admin'}`)}><div className="profile-avatar">{user.name?.slice(0, 1).toUpperCase()}</div><div className="profile-copy"><strong>{user.name}</strong><small>{isSuperAdmin ? 'Super Admin' : 'User Admin'}</small></div><Icon name="down" size={16} /></button></div></header>
        <div className="page-content">
          {page !== 'dashboard' && <div className="page-heading"><div><h1>{pageTitle[0]}</h1><p>{pageTitle[1]}</p></div><div className="page-heading-actions">{page === 'purchases' && isSuperAdmin && <button className="button button-primary" onClick={() => setModal({ type: 'paymentImport' })}><Icon name="upload" size={15} />Impor Pembayaran</button>}{page === 'salesHistory' && isSuperAdmin && <button className="button button-primary" onClick={() => setModal({ type: 'transactionImport' })}><Icon name="upload" size={15} />Impor Transaksi</button>}<div className="heading-date"><span className="date-dot" />{new Intl.DateTimeFormat('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(renderDate)}</div></div></div>}
          {page === 'dashboard' && <Dashboard data={data} setPage={navigate} openTransaction={(item) => setModal({ type: 'transactionDetail', transaction: item })} />}
          {(page === 'purchase' || page === 'sales') && (!isSuperAdmin && page === 'purchase' ? <TransactionHistory type="purchase" data={data} query={query} setQuery={setQuery} user={user} onOpen={(transaction) => setModal({ type: 'transactionDetail', transaction })} onCancel={(transaction) => setModal({ type: 'confirmCancel', transaction })} onPayment={(transaction) => setModal({ type: 'payment', transaction })} /> : <TransactionForm type={page === 'purchase' ? 'purchase' : 'sale'} data={data} busy={busy} onSubmit={(payload) => act(() => request('/transactions', { method: 'POST', body: JSON.stringify(payload) }), page === 'purchase' ? 'Barang masuk berhasil dicatat.' : 'Penjualan berhasil disimpan.')} />)}
          {(page === 'purchases' || page === 'salesHistory') && <TransactionHistory type={page === 'purchases' ? 'purchase' : 'sale'} data={data} query={query} setQuery={setQuery} user={user} onOpen={(transaction) => setModal({ type: 'transactionDetail', transaction })} onCancel={(transaction) => setModal({ type: 'confirmCancel', transaction })} onPayment={(transaction) => setModal({ type: 'payment', transaction })} />}
          {(page === 'products' || page === 'stock') && <ProductsPage data={data} query={query} setQuery={setQuery} page={page} user={user} onAdd={() => setModal({ type: 'product' })} onImport={() => setModal({ type: 'productImport' })} onStockIn={() => navigate('purchase')} onEdit={(product) => setModal({ type: 'product', product })} onAdjust={(product) => setModal({ type: 'adjustment', product })} onDelete={(product) => setModal({ type: 'confirmDeleteProduct', product })} />}
          {page === 'brands' && <BrandsPage data={data} query={query} setQuery={setQuery} user={user} onAdd={() => setModal({ type: 'brand' })} onEdit={(brand) => setModal({ type: 'brand', brand })} onDelete={(brand) => setModal({ type: 'confirmDeleteBrand', brand })} />}
          {page === 'movements' && <MovementPage data={data} query={query} setQuery={setQuery} />}
          {page === 'users' && isSuperAdmin && <UsersPage data={data} onAdd={() => setModal({ type: 'user' })} onDelete={(account) => setModal({ type: 'confirmDeleteUser', account })} />}
        </div>
      </main>
      {modal && <ModalHost modal={modal} setModal={setModal} data={data} busy={busy} act={act} onImportProducts={importProducts} onPreviewTransactions={previewTransactions} onImportTransactions={importTransactions} onPreviewPayments={previewPayments} onImportPayments={importPayments} />}
      {toast && <div className="toast"><span className="toast-check"><Icon name="check" size={15} /></span>{toast}</div>}
    </div>
  )
}

function AdminSalesDashboard({ user, data, busy, toast, onLogout, onSubmit }) {
  const summary = data.summary || {}
  const metrics = [
    { label: 'Barang', value: summary.products || 0, icon: 'box', tone: 'green' },
    { label: 'Supplier', value: summary.suppliers || 0, icon: 'bag', tone: 'blue' },
    { label: 'Pelanggan', value: summary.customers || 0, icon: 'users', tone: 'purple' },
    { label: 'Pengguna', value: summary.users || 0, icon: 'users', tone: 'orange' },
  ]

  return <div className="admin-pos-shell">
    <header className="admin-pos-topbar">
      <div className="brand-lockup"><div className="brand-mark">I<span>.</span></div><div><strong>IQNET<span>SPORT</span></strong><small>SPORTS STORE POS</small></div></div>
      <div className="admin-pos-account"><div className="profile-avatar">{user.name?.slice(0, 1).toUpperCase()}</div><div><strong>{user.name}</strong><small>User Admin</small></div><button className="button button-outline" onClick={onLogout} disabled={busy}><Icon name="logout" size={15} />Keluar</button></div>
    </header>
    <main className="admin-pos-content">
      <div className="admin-pos-heading">
        <div><div className="eyebrow"><span className="live-dot" />RINGKASAN TOKO</div><h1>Dashboard Penjualan</h1><p>Fokus pada pencatatan barang yang terjual.</p></div>
        <span className="today-pill"><Icon name="clock" size={15} />{new Intl.DateTimeFormat('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(renderDate)}</span>
      </div>
      <section className="admin-metrics" aria-label="Ringkasan toko">
        {metrics.map((metric) => <div className="admin-metric" key={metric.label}>
          <div className={`admin-metric-icon icon-${metric.tone}`}><Icon name={metric.icon} size={19} /></div>
          <div><span>{metric.label}</span><strong>{Number(metric.value).toLocaleString('id-ID')}</strong></div>
        </div>)}
      </section>
      <section className="admin-sales-section">
        <div className="admin-sales-heading"><div><h2>Input Penjualan</h2><p>Pilih barang, isi jumlah, dan catat pembayaran.</p></div><span className="admin-sales-tag"><Icon name="cart" size={15} />Kasir</span></div>
        <TransactionForm type="sale" data={data} busy={busy} onSubmit={onSubmit} />
      </section>
    </main>
    {toast && <div className="toast"><span className="toast-check"><Icon name="check" size={15} /></span>{toast}</div>}
  </div>
}

function NavItem({ icon, label, active, expanded, onClick }) {
  return <button className={`nav-item ${active ? 'nav-active' : ''}`} onClick={onClick}><Icon name={icon} /><span>{label}</span>{expanded !== undefined && <Icon name={expanded ? 'up' : 'down'} size={15} />}</button>
}

function SubNav({ items, page, setPage }) {
  return <div className="sub-nav">{items.map(([label, target]) => <button key={target} className={page === target ? 'sub-active' : ''} onClick={() => setPage(target)}><span className="sub-dot" />{label}</button>)}</div>
}

function Dashboard({ data, setPage, openTransaction }) {
  const summary = data.summary || {}
  const lowStock = data.products.filter((product) => product.stock <= product.minimum_stock)
  const salesToday = Number(summary.today_sales || 0)
  const purchaseToday = Number(summary.today_purchases || 0)
  const week = Array.from({ length: 7 }, (_, index) => {
    const day = new Date(renderDate)
    day.setDate(day.getDate() - (6 - index))
    const key = day.toISOString().slice(0, 10)
    return { day: new Intl.DateTimeFormat('id-ID', { weekday: 'short' }).format(day), amount: Number(summary.sales_by_day?.[key] || 0) }
  })
  const maxAmount = Math.max(...week.map((day) => day.amount), 1)

  return <div className="dashboard-page">
    <div className="welcome-row"><div><div className="eyebrow"><span className="live-dot" />RINGKASAN TOKO</div><h1>Selamat pagi, {data.user?.name?.split(' ')[0]} <span className="wave">✦</span></h1><p>Ini yang terjadi di toko Anda hari ini.</p></div><div className="welcome-actions"><span className="today-pill"><Icon name="clock" size={15} />{new Intl.DateTimeFormat('id-ID', { weekday: 'long', day: 'numeric', month: 'short', year: 'numeric' }).format(renderDate)}</span><button className="button button-primary" onClick={() => setPage('sales')}><Icon name="plus" size={17} />Transaksi baru</button></div></div>
    <div className="stats-grid">
      <StatCard label="Transaksi Penjualan" value={Number(summary.sales || 0).toLocaleString('id-ID')} note={`${money(salesToday)} hari ini`} icon="trend" tone="green" badge="Penjualan" />
      <StatCard label="Transaksi Pembelian" value={Number(summary.purchases || 0).toLocaleString('id-ID')} note={`${money(purchaseToday)} hari ini`} icon="bag" tone="blue" badge="Pembelian" />
      <StatCard label="Total Produk" value={Number(summary.products || 0).toLocaleString('id-ID')} note={`${data.brands.length} brand terdaftar`} icon="box" tone="purple" badge="Produk" />
      <StatCard label="Total Stok Barang" value={Number(summary.stock || 0).toLocaleString('id-ID')} note={`${lowStock.length} produk perlu restok`} icon="alert" tone={lowStock.length ? 'orange' : 'green'} badge="Inventory" />
    </div>
    <div className="dashboard-middle">
      <section className="card chart-card"><div className="card-heading"><div><h2>Ringkasan Penjualan</h2><p>Performa penjualan 7 hari terakhir</p></div><button className="select-pill" onClick={() => setPage('salesHistory')}>7 hari <Icon name="down" size={14} /></button></div><div className="chart-summary"><strong>{money(week.reduce((sum, day) => sum + day.amount, 0))}</strong><span className="trend-label"><Icon name="trend" size={14} />Minggu ini</span></div><div className="bar-chart">{week.map((day, index) => <div className="bar-column" key={`${day.day}-${index}`}><div className={`bar-track ${index === 6 ? 'bar-current' : ''}`}><div className="bar-fill" style={{ height: `${Math.max((day.amount / maxAmount) * 100, 4)}%` }} /></div><span>{day.day}</span></div>)}</div><div className="chart-baseline"><span>Rp 0</span><span>{money(maxAmount)}</span></div></section>
      <section className="card low-stock-card"><div className="card-heading"><div><h2>Stok Menipis <span className="count-badge">{lowStock.length}</span></h2><p>Produk yang perlu segera di-restock</p></div><button className="text-link" onClick={() => setPage('stock')}>Lihat semua <Icon name="arrow" size={15} /></button></div>{lowStock.length === 0 ? <EmptyState title="Semua stok aman" detail="Belum ada produk yang perlu di-restock." /> : <div className="low-stock-list">{lowStock.slice(0, 4).map((product) => <div className="low-stock-item" key={product.id}><ProductThumb product={product} /><div className="low-product-copy"><strong>{product.name}</strong><span>{product.sku} · {product.brand_name || 'Tanpa brand'}</span></div><div className="stock-level"><strong>{product.stock} <small>{product.unit}</small></strong><span>Min. {product.minimum_stock}</span></div></div>)}</div>}</section>
    </div>
    <section className="card recent-card"><div className="card-heading"><div><h2>Transaksi Terbaru</h2><p>Aktivitas transaksi toko Anda</p></div><button className="text-link" onClick={() => setPage('salesHistory')}>Lihat semua <Icon name="arrow" size={15} /></button></div><TransactionTable transactions={data.transactions.filter((item) => !item.cancelled).slice(0, 5)} onOpen={openTransaction} compact /></section>
    <div className="quick-actions"><div><div className="quick-icon quick-green"><Icon name="cart" /></div><strong>Mulai Penjualan</strong><span>Catat transaksi penjualan baru</span><button onClick={() => setPage('sales')}>Buat penjualan <Icon name="arrow" size={14} /></button></div>    <div><div className="quick-icon quick-blue"><Icon name="bag" /></div><strong>{data.user?.role === 'super_admin' ? 'Barang Masuk' : 'Riwayat Pembelian'}</strong><span>{data.user?.role === 'super_admin' ? 'Tambah stok dari supplier' : 'Lihat riwayat barang masuk'}</span><button onClick={() => setPage(data.user?.role === 'super_admin' ? 'purchase' : 'purchases')}>{data.user?.role === 'super_admin' ? 'Catat barang masuk' : 'Lihat riwayat'} <Icon name="arrow" size={14} /></button></div><div><div className="quick-icon quick-orange"><Icon name="box" /></div><strong>Kelola Inventory</strong><span>Pantau stok dan data barang</span><button onClick={() => setPage('stock')}>Lihat inventory <Icon name="arrow" size={14} /></button></div></div>
  </div>
}

function StatCard({ label, value, note, icon, tone, badge }) {
  return <div className="stat-card"><div className="stat-top"><div className={`stat-icon icon-${tone}`}><Icon name={icon} size={19} /></div><span className={`stat-badge badge-${tone}`}>{badge}</span></div><span className="stat-label">{label}</span><strong className="stat-value">{value}</strong><span className="stat-note">{note}</span></div>
}

function TransactionForm({ type, data, busy, onSubmit }) {
  const purchase = type === 'purchase'
  const [invoice, setInvoice] = useState(makeInvoice(type))
  const [transactionDate, setTransactionDate] = useState(today())
  const [paymentDate, setPaymentDate] = useState(today())
  const [supplier, setSupplier] = useState('')
  const [customer, setCustomer] = useState('')
  const [method, setMethod] = useState('Tunai')
  const [paid, setPaid] = useState('')
  const [lines, setLines] = useState([{ product_id: '', quantity: 1, unit_price: '' }])
  const products = data.products.filter((product) => product.active)
  const total = lines.reduce((sum, line) => sum + Number(line.quantity || 0) * Number(line.unit_price || 0), 0)
  const paidAmount = Number(paid || 0)
  const remaining = Math.max(total - paidAmount, 0)
  const change = Math.max(paidAmount - total, 0)

  const updateLine = (index, key, value) => setLines((current) => current.map((line, i) => {
    if (i !== index) return line
    if (key === 'product_id') {
      const selected = products.find((product) => String(product.id) === value)
      return { ...line, product_id: value, unit_price: selected ? String(purchase ? selected.purchase_price : selected.selling_price) : '' }
    }
    return { ...line, [key]: value }
  }))

  const submit = async (event) => {
    event.preventDefault()
    if (!lines.length || lines.some((line) => !line.product_id)) return
    const saved = await onSubmit({
      type, invoice_number: invoice, transaction_date: transactionDate,
      supplier_name: supplier, customer_name: customer, payment_method: method,
      amount_paid: paidAmount, payment_date: paymentDate,
      items: lines.map((line) => ({ product_id: Number(line.product_id), quantity: Number(line.quantity), unit_price: Number(line.unit_price) })),
      ...(purchase ? { amount_paid: paidAmount } : { amount_received: paidAmount }),
    })
    if (saved) {
      setInvoice(makeInvoice(type))
      setTransactionDate(today())
      setPaymentDate(today())
      setSupplier('')
      setCustomer('')
      setMethod('Tunai')
      setPaid('')
      setLines([{ product_id: '', quantity: 1, unit_price: '' }])
    }
  }

  return <form className="transaction-layout" onSubmit={submit}>
    <div className="transaction-main">
      <section className="card form-card"><div className="form-section-title"><div className={`section-number ${purchase ? 'number-blue' : 'number-green'}`}>01</div><div><h2>Informasi Transaksi</h2><p>Lengkapi detail transaksi berikut.</p></div></div><div className="form-grid"><label className="field"><span>Nomor Invoice <b>*</b></span><div className="input-with-action"><input required value={invoice} onChange={(event) => setInvoice(event.target.value)} /><button type="button" className="input-action" onClick={() => setInvoice(makeInvoice(type))}>Buat otomatis</button></div></label><label className="field"><span>Tanggal {purchase ? 'Pembelian' : 'Penjualan'} <b>*</b></span><input type="date" required value={transactionDate} onChange={(event) => setTransactionDate(event.target.value)} /></label>{purchase ? <label className="field field-full"><span>Supplier <b>*</b></span><input required list="suppliers" placeholder="Pilih atau masukkan nama supplier" value={supplier} onChange={(event) => setSupplier(event.target.value)} /><datalist id="suppliers">{data.suppliers.map((item) => <option value={item.name} key={item.id} />)}</datalist></label> : <><label className="field"><span>Nama Pelanggan</span><input placeholder="Nama pelanggan (opsional)" value={customer} onChange={(event) => setCustomer(event.target.value)} /></label><label className="field"><span>Metode Pembayaran <b>*</b></span><select required value={method} onChange={(event) => setMethod(event.target.value)}>{['Tunai', 'Transfer', 'QRIS', 'Debit', 'Kredit'].map((item) => <option key={item}>{item}</option>)}</select></label></>}</div></section>
      <section className="card form-card"><div className="form-section-title"><div className={`section-number ${purchase ? 'number-blue' : 'number-green'}`}>02</div><div><h2>Daftar Barang</h2><p>Pilih barang dan masukkan jumlah yang {purchase ? 'dibeli' : 'dijual'}.</p></div><span className="line-count">{lines.length} barang</span></div><div className="line-head"><span>PRODUK</span><span>JUMLAH</span><span>HARGA SATUAN</span><span>SUBTOTAL</span><span /></div><div className="line-items">{lines.map((line, index) => {
        const selected = products.find((product) => String(product.id) === String(line.product_id))
        return <div className="transaction-line" key={index}><select required value={line.product_id} onChange={(event) => updateLine(index, 'product_id', event.target.value)}><option value="">Pilih barang...</option>{products.map((product) => <option key={product.id} value={product.id}>{product.name} · stok {product.stock}</option>)}</select><div className="quantity-input"><button type="button" onClick={() => updateLine(index, 'quantity', Math.max(Number(line.quantity) - 1, 1))}>−</button><input type="number" min="1" required value={line.quantity} onChange={(event) => updateLine(index, 'quantity', event.target.value)} /><button type="button" onClick={() => updateLine(index, 'quantity', Number(line.quantity || 0) + 1)}>+</button></div><div className="price-input"><span>Rp</span><input type="number" min="0" required value={line.unit_price} readOnly={!purchase} onChange={(event) => updateLine(index, 'unit_price', event.target.value)} /></div><strong className="line-subtotal">{money(Number(line.quantity || 0) * Number(line.unit_price || 0))}</strong><button className="remove-line" type="button" aria-label="Hapus baris" disabled={lines.length === 1} onClick={() => setLines((current) => current.filter((_, i) => i !== index))}><Icon name="trash" size={16} /></button>{selected && !purchase && Number(line.quantity) > selected.stock && <small className="stock-warning">Stok tersedia {selected.stock} {selected.unit}</small>}</div>
      })}</div><button type="button" className="add-line" onClick={() => setLines((current) => [...current, { product_id: '', quantity: 1, unit_price: '' }])}><Icon name="plus" size={16} />Tambah barang</button></section>
      <section className="card form-card payment-card"><div className="form-section-title"><div className={`section-number ${purchase ? 'number-blue' : 'number-green'}`}>03</div><div><h2>Pembayaran</h2><p>{purchase ? 'Catat jumlah pembayaran barang masuk.' : 'Penjualan wajib lunas. Uang lebih akan dihitung sebagai kembalian.'}</p></div></div><div className="form-grid"><label className="field"><span>Tanggal Pembayaran <b>*</b></span><input type="date" required value={paymentDate} onChange={(event) => setPaymentDate(event.target.value)} /></label><label className="field"><span>{purchase ? 'Jumlah Dibayar' : 'Uang Diterima'} <b>*</b></span><div className="price-input full-price"><span>Rp</span><input type="number" min={purchase ? 0 : total} max={!purchase && method !== 'Tunai' ? total : undefined} required value={paid} placeholder="0" onChange={(event) => setPaid(event.target.value)} /></div></label></div>{!purchase && paidAmount < total && total > 0 && <p className="sale-payment-warning">Pembayaran kurang {money(total - paidAmount)}. Penjualan tidak dapat disimpan sebelum lunas.</p>}</section>
    </div>
    <aside className="transaction-aside"><div className="card summary-card"><div className="summary-head"><span>RINGKASAN</span><div className={`summary-type ${purchase ? 'type-purchase' : 'type-sale'}`}>{purchase ? 'Barang Masuk' : 'Penjualan'}</div></div><div className="summary-rows"><div><span>Jumlah barang</span><strong>{lines.reduce((sum, line) => sum + Number(line.quantity || 0), 0)} item</strong></div><div><span>Subtotal</span><strong>{money(total)}</strong></div><div className="summary-total"><span>Total transaksi</span><strong>{money(total)}</strong></div><div><span>{purchase ? 'Dibayar' : 'Uang diterima'}</span><strong>{money(paidAmount)}</strong></div>{change > 0 && <div><span>Kembalian</span><strong className="change-value">{money(change)}</strong></div>}<div className="remaining-row"><span>{purchase ? 'Sisa pembayaran' : 'Status pembayaran'}</span><strong className={purchase && remaining > 0 ? 'remaining-value' : 'change-value'}>{purchase ? money(remaining) : paidAmount >= total && total > 0 ? 'Lunas' : 'Belum lunas'}</strong></div></div>{purchase && <div className="payment-status"><span>Status pembayaran</span><PaymentBadge status={paidAmount >= total && total > 0 ? 'Lunas' : paidAmount > 0 ? 'Dibayar Sebagian' : 'Belum Lunas'} /></div>}<button type="submit" className={`button button-submit ${purchase ? 'submit-blue' : ''}`} disabled={busy || !total || lines.some((line) => !line.product_id) || (!purchase && paidAmount < total) || (!purchase && method !== 'Tunai' && paidAmount > total)}><Icon name="check" size={17} />{busy ? 'Menyimpan...' : `Simpan ${purchase ? 'Barang Masuk' : 'Penjualan'}`}<Icon name="arrow" size={16} /></button><p className="secure-note"><Icon name="check" size={14} />Stok akan diperbarui otomatis</p></div><div className="aside-tip"><div className="tip-mark">i</div><p>{purchase ? 'Barang yang diterima akan otomatis ditambahkan ke stok setelah dicatat.' : 'Pembayaran wajib lunas. Kembalian dihitung otomatis untuk pembayaran tunai.'}</p></div></aside>
  </form>
}

function TransactionHistory({ type, data, query, setQuery, user, onOpen, onCancel, onPayment }) {
  const [status, setStatus] = useState('Semua status')
  const [history, setHistory] = useState({ transactions: [], total: 0, current_page: 1, last_page: 1, per_page: 50 })
  const [currentPage, setCurrentPage] = useState(1)
  const [loadingHistory, setLoadingHistory] = useState(true)
  const [historyError, setHistoryError] = useState('')

  useEffect(() => {
    let active = true
    const filters = new URLSearchParams({ type, page: String(currentPage) })
    if (query.trim()) filters.set('query', query.trim())
    if (status !== 'Semua status') filters.set('status', status)
    setLoadingHistory(true)
    setHistoryError('')
    const timer = window.setTimeout(() => {
      request(`/transactions/history?${filters.toString()}`)
        .then((result) => { if (active) setHistory(result) })
        .catch((error) => { if (active) setHistoryError(error.message) })
        .finally(() => { if (active) setLoadingHistory(false) })
    }, query ? 250 : 0)

    return () => {
      active = false
      window.clearTimeout(timer)
    }
  }, [data, type, currentPage, query, status])

  const transactions = history.transactions
  const firstResult = history.total ? (history.current_page - 1) * history.per_page + 1 : 0
  const lastResult = Math.min(history.current_page * history.per_page, history.total)

  return <section className="card data-card">
    <div className="table-toolbar">
      <div className="table-search"><Icon name="search" size={17} /><input value={query} onChange={(event) => { setQuery(event.target.value); setCurrentPage(1) }} placeholder="Cari invoice, brand, atau nama..." /></div>
      <div className="table-tools">
        <select value={status} onChange={(event) => { setStatus(event.target.value); setCurrentPage(1) }}><option>Semua status</option>{['Lunas', 'Belum Lunas', 'Dibayar Sebagian', 'Dibatalkan'].map((item) => <option key={item}>{item}</option>)}</select>
        <button className="button button-outline" onClick={() => { setStatus('Semua status'); setQuery(''); setCurrentPage(1) }}><Icon name="filter" size={16} />Filter</button>
      </div>
    </div>
    {loadingHistory ? <EmptyState title="Memuat transaksi" detail="Mengambil riwayat transaksi..." /> : historyError ? <EmptyState title="Riwayat transaksi gagal dimuat" detail={historyError} /> : transactions.length ? <div className="table-scroll"><table>
      <thead><tr><th>NO. INVOICE</th><th>TANGGAL</th><th>{type === 'purchase' ? 'SUPPLIER' : 'BRAND / PELANGGAN'}</th><th>JUMLAH ITEM</th><th>TOTAL</th><th>STATUS</th><th /></tr></thead>
      <tbody>{transactions.map((item) => <tr key={item.id}>
        <td><button className="invoice-link" onClick={() => onOpen(item)}>{item.invoice_number}</button></td>
        <td>{dateLabel(item.transaction_date)}</td>
        <td><strong className="table-primary">{type === 'purchase' ? item.supplier_name : item.brand_name || item.customer_name || 'Pelanggan umum'}</strong></td>
        <td>{item.brand_name && !(item.items || []).length ? 'Ringkasan' : `${(item.items || []).reduce((sum, line) => sum + Number(line.quantity), 0)} item`}</td>
        <td><strong className="table-primary">{money(item.total)}</strong></td>
        <td><PaymentBadge status={item.status} /></td>
        <td><div className="row-actions">
          <button title="Lihat invoice" onClick={() => onOpen(item)}><Icon name="printer" size={16} /></button>
          {Number(item.total) > Number(item.amount_paid) && !item.cancelled && <button title="Tambah pembayaran" onClick={() => onPayment(item)}><Icon name="plus" size={16} /></button>}
          {user.role === 'super_admin' && !item.cancelled && <button title="Batalkan transaksi" onClick={() => onCancel(item)}><Icon name="trash" size={16} /></button>}
        </div></td>
      </tr>)}</tbody>
    </table></div> : <EmptyState title="Belum ada transaksi" detail="Transaksi yang cocok akan muncul di sini." />}
    {!loadingHistory && !historyError && history.total > 0 && <div className="table-footer">
      <span>Menampilkan <strong>{firstResult}–{lastResult}</strong> dari <strong>{history.total.toLocaleString('id-ID')}</strong> transaksi</span>
      <div className="table-pagination">
        <button className="button button-outline" disabled={currentPage <= 1} onClick={() => setCurrentPage((page) => page - 1)}>Sebelumnya</button>
        <span>Halaman {history.current_page} / {history.last_page}</span>
        <button className="button button-outline" disabled={currentPage >= history.last_page} onClick={() => setCurrentPage((page) => page + 1)}>Berikutnya</button>
      </div>
    </div>}
  </section>
}

function TransactionTable({ transactions, onOpen, compact }) {
  if (!transactions.length) return <EmptyState title="Belum ada transaksi" detail="Transaksi terbaru akan muncul di sini." />
  return <div className="table-scroll"><table><thead><tr><th>NO. INVOICE</th><th>JENIS</th><th>TANGGAL</th><th>BRAND / PELANGGAN / SUPPLIER</th><th>TOTAL</th><th>STATUS</th>{!compact && <th />}</tr></thead><tbody>{transactions.map((item) => <tr key={item.id}><td><button className="invoice-link" onClick={() => onOpen(item)}>{item.invoice_number}</button></td><td><span className={`type-chip ${item.type === 'sale' ? 'chip-sale' : 'chip-purchase'}`}><span />{item.type === 'sale' ? 'Penjualan' : 'Pembelian'}</span></td><td>{dateLabel(item.transaction_date)}</td><td>{item.type === 'sale' ? item.brand_name || item.customer_name || 'Pelanggan umum' : item.supplier_name}</td><td><strong className="table-primary">{money(item.total)}</strong></td><td><PaymentBadge status={item.status} /></td>{!compact && <td><button className="icon-button" onClick={() => onOpen(item)}><Icon name="arrow" size={16} /></button></td>}</tr>)}</tbody></table></div>
}

function ProductsPage({ data, query, setQuery, page, user, onAdd, onImport, onStockIn, onEdit, onAdjust, onDelete }) {
  const [category, setCategory] = useState('Semua kategori')
  const [stockStatus, setStockStatus] = useState('Semua stok')
  const isStock = page === 'stock'
  const filtered = data.products
    .filter((product) => [product.name, product.sku, product.brand_name].join(' ').toLowerCase().includes(query.toLowerCase()))
    .filter((product) => isStock || category === 'Semua kategori' || product.category === category)
    .filter((product) => !isStock || stockStatus === 'Semua stok' || (stockStatus === 'Menipis' && product.stock > 0 && product.stock <= product.minimum_stock) || (stockStatus === 'Habis' && product.stock <= 0))
  const categories = [...new Set(data.products.map((product) => product.category))]
  return <section className="card data-card">
    <div className="table-toolbar">
      <div className="table-search"><Icon name="search" size={17} /><input value={query} onChange={(event) => setQuery(event.target.value)} placeholder="Cari nama barang atau SKU..." /></div>
      <div className="table-tools">
        <select value={isStock ? stockStatus : category} onChange={(event) => isStock ? setStockStatus(event.target.value) : setCategory(event.target.value)}>
          {(isStock ? ['Semua stok', 'Menipis', 'Habis'] : ['Semua kategori', ...categories]).map((item) => <option key={item}>{item}</option>)}
        </select>
        {user.role === 'super_admin' && !isStock && <><button className="button button-outline" onClick={onImport}><Icon name="upload" size={16} />Import Excel</button><button className="button button-primary" onClick={onAdd}><Icon name="plus" size={16} />Tambah Barang</button></>}
        {isStock && <button className="button button-outline" onClick={() => setStockStatus('Semua stok')}><Icon name="filter" size={16} />Reset</button>}
        {isStock && user.role === 'super_admin' && <button className="button button-primary" onClick={onStockIn}><Icon name="plus" size={16} />Barang Masuk</button>}
      </div>
    </div>
    {filtered.length ? <div className="table-scroll"><table><thead><tr><th>BARANG</th><th>BRAND</th><th>KATEGORI</th><th>HARGA BELI</th><th>HARGA JUAL</th><th>STOK</th><th>STATUS STOK</th><th /></tr></thead><tbody>{filtered.map((product) => <tr key={product.id}><td><div className="product-cell"><ProductThumb product={product} /><div><strong className="table-primary">{product.name}</strong><span>{product.sku} · / {product.unit}</span></div></div></td><td>{product.brand_name || '—'}</td><td><span className="category-chip">{product.category}</span></td><td>{money(product.purchase_price)}</td><td><strong className="table-primary">{money(product.selling_price)}</strong></td><td><strong className={product.stock <= product.minimum_stock ? 'stock-low' : 'stock-ok'}>{product.stock} <small>{product.unit}</small></strong><span className="stock-min">Min. {product.minimum_stock}</span></td><td><StockBadge product={product} /></td><td><div className="row-actions">{user.role === 'super_admin' && (isStock
      ? <button title="Sesuaikan stok" onClick={() => onAdjust(product)}><Icon name="edit" size={16} /></button>
      : <><button title="Edit barang" onClick={() => onEdit(product)}><Icon name="edit" size={16} /></button><button title="Nonaktifkan barang" onClick={() => onDelete(product)}><Icon name="trash" size={16} /></button></>)}</div></td></tr>)}</tbody></table></div> : <EmptyState title="Barang tidak ditemukan" detail={isStock ? 'Tidak ada barang yang cocok dengan filter stok.' : 'Coba ubah kata kunci pencarian Anda.'} />}
    {filtered.length > 0 && <div className="table-footer"><span>Menampilkan <strong>{filtered.length}</strong> dari <strong>{data.products.length}</strong> barang</span><span>Stok total <strong>{data.summary?.stock || 0} unit</strong></span></div>}
  </section>
}

function BrandsPage({ data, query, setQuery, user, onAdd, onEdit, onDelete }) {
  const filtered = data.brands.filter((brand) => brand.name.toLowerCase().includes(query.toLowerCase()))
  return <section className="card data-card"><div className="table-toolbar"><div className="table-search"><Icon name="search" size={17} /><input value={query} onChange={(event) => setQuery(event.target.value)} placeholder="Cari brand..." /></div>{user.role === 'super_admin' && <button className="button button-primary" onClick={onAdd}><Icon name="plus" size={16} />Tambah Brand</button>}</div>{filtered.length ? <div className="table-scroll"><table><thead><tr><th>NAMA BRAND</th><th>JUMLAH PRODUK</th><th>STATUS</th><th /></tr></thead><tbody>{filtered.map((brand, index) => <tr key={brand.id}><td><div className="brand-cell"><div className={`brand-color brand-color-${index % 5}`}>{brand.name.slice(0, 1).toUpperCase()}</div><strong className="table-primary">{brand.name}</strong></div></td><td>{data.products.filter((product) => product.brand_id === brand.id).length} produk</td><td><span className="status-active"><i />Aktif</span></td><td><div className="row-actions">{user.role === 'super_admin' && <><button title="Edit brand" onClick={() => onEdit(brand)}><Icon name="edit" size={16} /></button><button title="Hapus brand" onClick={() => onDelete(brand)}><Icon name="trash" size={16} /></button></>}</div></td></tr>)}</tbody></table></div> : <EmptyState title="Belum ada brand" detail="Brand yang Anda tambahkan akan muncul di sini." />}</section>
}

function MovementPage({ data, query, setQuery }) {
  const [filter, setFilter] = useState('Semua perubahan')
  const movements = data.movements.filter((item) => [item.product_name, item.sku, item.note, item.type].join(' ').toLowerCase().includes(query.toLowerCase())).filter((item) => filter === 'Semua perubahan' || item.type === filter)
  return <section className="card data-card"><div className="table-toolbar"><div className="table-search"><Icon name="search" size={17} /><input value={query} onChange={(event) => setQuery(event.target.value)} placeholder="Cari barang atau catatan..." /></div><div className="table-tools"><select value={filter} onChange={(event) => setFilter(event.target.value)}><option>Semua perubahan</option>{['Pembelian', 'Penjualan', 'Penyesuaian', 'Pembatalan', 'Stok Awal'].map((item) => <option key={item}>{item}</option>)}</select></div></div>{movements.length ? <div className="table-scroll"><table><thead><tr><th>TANGGAL</th><th>BARANG</th><th>JENIS PERUBAHAN</th><th>PERUBAHAN</th><th>STOK SEBELUM</th><th>STOK SESUDAH</th><th>CATATAN</th></tr></thead><tbody>{movements.map((item) => <tr key={item.id}><td>{dateLabel(String(item.created_at).slice(0, 10))}<span className="stock-min">{timeLabel(item.created_at)}</span></td><td><strong className="table-primary">{item.product_name}</strong><span className="stock-min">{item.sku}</span></td><td><span className={`type-chip ${item.quantity > 0 ? 'chip-sale' : 'chip-purchase'}`}><span />{item.type}</span></td><td><strong className={item.quantity > 0 ? 'stock-ok' : 'stock-low'}>{item.quantity > 0 ? '+' : ''}{item.quantity}</strong></td><td>{item.stock_before}</td><td><strong>{item.stock_after}</strong></td><td>{item.note || '—'}</td></tr>)}</tbody></table></div> : <EmptyState title="Belum ada riwayat stok" detail="Setiap perubahan stok barang akan tercatat di sini." />}{movements.length > 0 && <div className="table-footer"><span>Menampilkan <strong>{movements.length}</strong> perubahan</span></div>}</section>
}

function UsersPage({ data, onAdd, onDelete }) {
  return <section className="card data-card"><div className="table-toolbar"><div><h2 className="toolbar-title">Pengguna toko</h2><p className="toolbar-subtitle">Akun yang dapat mengakses sistem POS.</p></div><button className="button button-primary" onClick={onAdd}><Icon name="plus" size={16} />Tambah User</button></div>{data.users.length ? <div className="table-scroll"><table><thead><tr><th>NAMA</th><th>EMAIL</th><th>ROLE</th><th>STATUS</th><th /></tr></thead><tbody>{data.users.map((account) => <tr key={account.id}><td><div className="profile-table"><div className="profile-avatar">{account.name.slice(0, 1).toUpperCase()}</div><strong className="table-primary">{account.name}</strong></div></td><td>{account.email}</td><td><span className={`role-chip ${account.role === 'super_admin' ? 'role-super' : ''}`}>{account.role === 'super_admin' ? 'Super Admin' : 'User Admin'}</span></td><td><span className="status-active"><i />Aktif</span></td><td><div className="row-actions"><button title="Hapus pengguna" onClick={() => onDelete(account)}><Icon name="trash" size={16} /></button></div></td></tr>)}</tbody></table></div> : <EmptyState title="Belum ada user" detail="Tambahkan user admin untuk membantu operasional toko." />}</section>
}

function ProductThumb({ product }) {
  const colors = ['thumb-green', 'thumb-blue', 'thumb-orange', 'thumb-lilac']
  const color = colors[(Number(product.id) || 0) % colors.length]
  return <div className={`product-thumb ${color}`}>{product.image_path ? <img src={`/api/products/${product.id}/image`} alt={product.name} /> : <Icon name="shoe" size={18} />}</div>
}

function PaymentBadge({ status }) {
  const style = status === 'Lunas' ? 'payment-paid' : status === 'Dibayar Sebagian' ? 'payment-partial' : status === 'Dibatalkan' ? 'payment-cancelled' : 'payment-unpaid'
  return <span className={`payment-badge ${style}`}><i />{status}</span>
}

function StockBadge({ product }) {
  const status = product.stock <= 0 ? 'Habis' : product.stock <= product.minimum_stock ? 'Menipis' : 'Tersedia'
  return <span className={`stock-badge ${status === 'Tersedia' ? 'stock-good' : status === 'Habis' ? 'stock-empty' : 'stock-warning-badge'}`}><i />{status}</span>
}

function EmptyState({ title, detail }) {
  return <div className="empty-state"><div className="empty-icon"><Icon name="box" size={22} /></div><strong>{title}</strong><span>{detail}</span></div>
}

function LoginScreen({ login, setLogin, submit, busy, toast }) {
  return (
    <div className="login-page">
      <div className="login-art">
        <div className="login-art-glow" />
        <div className="brand-lockup login-brand">
          <div className="brand-mark">I<span>.</span></div>
          <div><strong>IQNET<span>SPORT</span></strong><small>SPORTS STORE POS</small></div>
        </div>
        <div className="login-art-content">
          <div className="login-art-label"><span />TOKO SEPATU • SISTEM KASIR</div>
          <h1>Temukan langkah<br />terbaik Anda.</h1>
          <p>Kelola penjualan, pembelian, dan stok produk sepatu IQNETSPORT dalam satu tempat.</p>
          <div className="login-feature"><span><Icon name="check" size={15} /></span>Semua operasional dalam satu tempat</div>
          <div className="login-feature"><span><Icon name="check" size={15} /></span>Data tersimpan aman di database</div>
          <div className="login-illustration">
            <div className="illustration-card">
              <div className="illustration-bar" /><div className="illustration-bar short" />
              <div className="illustration-bars"><i /><i /><i /><i /><i /><i /><i /></div>
              <div className="illustration-line" />
            </div>
            <div className="illustration-float float-one"><span>↗</span><div><b>Penjualan</b><strong>+24,8%</strong></div></div>
            <div className="illustration-float float-two"><div className="float-dot" /><div><b>Transaksi</b><strong>Hari ini</strong></div><span>12</span></div>
          </div>
        </div>
        <div className="login-art-footer">© {appYear} IQNETSPORT <span>•</span> Sistem Kasir Toko Sepatu</div>
      </div>
      <div className="login-form-side">
        <form className="login-form" onSubmit={submit}>
          <div className="login-welcome">
            <div className="login-mobile-mark">I<span>.</span></div>
            <span className="eyebrow">SELAMAT DATANG KEMBALI</span>
            <h2>Masuk ke akun Anda</h2>
            <p>Masukkan detail akun untuk melanjutkan.</p>
          </div>
          <label className="field"><span>Email</span><input type="email" autoComplete="username" required value={login.email} onChange={(event) => setLogin({ ...login, email: event.target.value })} /></label>
          <label className="field"><span>Kata sandi</span><input type="password" autoComplete="current-password" required value={login.password} onChange={(event) => setLogin({ ...login, password: event.target.value })} /></label>
          <button className="button button-primary login-submit" disabled={busy}>{busy ? 'Memeriksa...' : 'Masuk'}<Icon name="arrow" size={17} /></button>
          <p className="login-role-note">Role ditentukan otomatis berdasarkan email. User Admin dibuat oleh Super Admin.</p>
          <div className="login-security"><Icon name="check" size={14} />Koneksi aman dan terenkripsi</div>
        </form>
        <div className="login-side-footer">© {appYear} IQNETSPORT</div>
      </div>
      {toast && <div className="toast login-toast">{toast}</div>}
    </div>
  )
}

function ModalHost({ modal, setModal, data, busy, act, onImportProducts, onPreviewTransactions, onImportTransactions, onPreviewPayments, onImportPayments }) {
  const close = () => setModal(null)
  const confirm = (title, description, label, action, tone = 'danger') => <Modal title={title} onClose={close}><p className="modal-description">{description}</p><div className="modal-actions"><button className="button button-outline" onClick={close}>Batal</button><button className={`button ${tone === 'danger' ? 'button-danger' : 'button-primary'}`} disabled={busy} onClick={action}>{busy ? 'Memproses...' : label}</button></div></Modal>

  if (modal.type === 'product') return <ProductModal product={modal.product} data={data} busy={busy} close={close} act={act} />
  if (modal.type === 'productImport') return <ProductImportModal data={data} busy={busy} close={close} onImport={onImportProducts} />
  if (modal.type === 'transactionImport') return <TransactionImportModal data={data} busy={busy} close={close} onPreview={onPreviewTransactions} onImport={onImportTransactions} />
  if (modal.type === 'paymentImport') return <PaymentImportModal data={data} busy={busy} close={close} onPreview={onPreviewPayments} onImport={onImportPayments} />
  if (modal.type === 'brand') return <BrandModal brand={modal.brand} busy={busy} close={close} act={act} />
  if (modal.type === 'adjustment') return <AdjustmentModal product={modal.product} busy={busy} close={close} act={act} />
  if (modal.type === 'user') return <UserModal busy={busy} close={close} act={act} />
  if (modal.type === 'payment') return <PaymentModal transaction={modal.transaction} busy={busy} close={close} act={act} />
  if (modal.type === 'transactionDetail') return <TransactionDetail transaction={modal.transaction} close={close} />
  if (modal.type === 'confirmCancel') return confirm('Batalkan transaksi?', modal.transaction.import_id
    ? `Riwayat transaksi impor ${modal.transaction.invoice_number} akan dibatalkan tanpa mengubah stok.`
    : `Transaksi ${modal.transaction.invoice_number} akan dibatalkan dan perubahan stok akan dikembalikan.`, 'Ya, batalkan', () => act(() => request(`/transactions/${modal.transaction.id}/cancel`, { method: 'POST' }), 'Transaksi berhasil dibatalkan.'))
  if (modal.type === 'confirmDeleteProduct') return confirm('Nonaktifkan barang?', `${modal.product.name} tidak akan muncul lagi dalam transaksi baru. Riwayat yang sudah ada tetap tersimpan.`, 'Nonaktifkan', () => act(() => request(`/products/${modal.product.id}`, { method: 'DELETE' }), 'Barang berhasil dinonaktifkan.'))
  if (modal.type === 'confirmDeleteBrand') return confirm('Hapus brand?', `Brand “${modal.brand.name}” akan dihapus dari daftar.`, 'Hapus brand', () => act(() => request(`/brands/${modal.brand.id}`, { method: 'DELETE' }), 'Brand berhasil dihapus.'))
  if (modal.type === 'confirmDeleteUser') return confirm('Hapus akun pengguna?', `Akun ${modal.account.name} tidak lagi dapat mengakses sistem.`, 'Hapus akun', () => act(() => request(`/users/${modal.account.id}`, { method: 'DELETE' }), 'Akun pengguna berhasil dihapus.'))
  return null
}

function Modal({ title, children, onClose, wide = false }) {
  return <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose() }}><section className={`modal ${wide ? 'modal-wide' : ''}`} role="dialog" aria-modal="true" aria-label={title}><div className="modal-head"><div><h2>{title}</h2></div><button className="icon-button" aria-label="Tutup" onClick={onClose}><Icon name="close" /></button></div>{children}</section></div>
}

function ProductModal({ product, data, busy, close, act }) {
  const [form, setForm] = useState({ sku: product?.sku || '', name: product?.name || '', brand_id: product?.brand_id || '', category: product?.category || '', purchase_price: product?.purchase_price || '', selling_price: product?.selling_price || '', minimum_stock: product?.minimum_stock ?? 5, unit: product?.unit || 'pcs' })
  const [imageFile, setImageFile] = useState(null)
  const update = (key, value) => setForm((current) => ({ ...current, [key]: value }))
  const submit = (event) => {
    event.preventDefault()
    const payload = new FormData()
    Object.entries({ ...form, id: product?.id, brand_id: form.brand_id || '' }).forEach(([key, value]) => {
      if (value !== undefined && value !== null) payload.append(key, String(value))
    })
    if (imageFile) payload.append('image', imageFile)
    act(() => request('/products', { method: 'POST', body: payload }), product ? 'Barang berhasil diperbarui.' : 'Barang berhasil ditambahkan.')
  }
  return <Modal title={product ? 'Edit Barang' : 'Tambah Barang Baru'} onClose={close}><form className="modal-form" onSubmit={submit}><div className="form-grid"><label className="field"><span>Kode SKU <b>*</b></span><input required value={form.sku} onChange={(event) => update('sku', event.target.value)} placeholder="Contoh: IQN-S004-42" /></label><label className="field"><span>Nama Barang <b>*</b></span><input required value={form.name} onChange={(event) => update('name', event.target.value)} /></label><label className="field"><span>Brand</span><select value={form.brand_id} onChange={(event) => update('brand_id', event.target.value)}><option value="">Pilih brand</option>{data.brands.map((brand) => <option key={brand.id} value={brand.id}>{brand.name}</option>)}</select></label><label className="field"><span>Kategori <b>*</b></span><input required value={form.category} onChange={(event) => update('category', event.target.value)} placeholder="Contoh: Sepatu Lari" /></label><label className="field"><span>Harga Beli <b>*</b></span><input type="number" min="0" required value={form.purchase_price} onChange={(event) => update('purchase_price', event.target.value)} /></label><label className="field"><span>Harga Jual <b>*</b></span><input type="number" min="0" required value={form.selling_price} onChange={(event) => update('selling_price', event.target.value)} /></label><label className="field"><span>Stok Minimum <b>*</b></span><input type="number" min="0" required value={form.minimum_stock} onChange={(event) => update('minimum_stock', event.target.value)} /></label><label className="field"><span>Satuan <b>*</b></span><input required value={form.unit} onChange={(event) => update('unit', event.target.value)} /></label></div><label className="field"><span>Foto Produk (JPG, PNG, WebP; maks. 5 MB)</span><input type="file" accept="image/jpeg,image/png,image/webp" onChange={(event) => setImageFile(event.target.files?.[0] || null)} /><small className="upload-hint">{imageFile ? imageFile.name : product?.image_path ? 'Foto saat ini dipertahankan jika tidak memilih foto baru.' : 'Pilih foto produk untuk ditampilkan di daftar barang.'}</small></label><div className="modal-note"><Icon name="alert" size={16} />Stok awal diatur melalui menu Stok Barang agar tercatat di riwayat.</div><div className="modal-actions"><button type="button" className="button button-outline" onClick={close}>Batal</button><button className="button button-primary" disabled={busy}>{busy ? 'Menyimpan...' : product ? 'Simpan Perubahan' : 'Tambah Barang'}</button></div></form></Modal>
}

function ProductImportModal({ data, busy, close, onImport }) {
  const [excelFile, setExcelFile] = useState(null)
  const [pdfFile, setPdfFile] = useState(null)
  const submit = (event) => {
    event.preventDefault()
    const formData = new FormData()
    formData.append('excel', excelFile)
    if (pdfFile) formData.append('pdf', pdfFile)
    onImport(formData)
  }

  return <Modal title="Import Barang dari Excel" onClose={close} wide>
    <form className="modal-form" onSubmit={submit}>
      <label className="field"><span>File Excel <b>*</b> (.xlsx atau .xls, maks. 20 MB)</span><input type="file" accept=".xlsx,.xls,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel" required onChange={(event) => setExcelFile(event.target.files?.[0] || null)} /><small className="upload-hint">{excelFile?.name || 'SKU yang sudah ada akan diperbarui dan diaktifkan kembali.'}</small></label>
      <label className="field"><span>Lampiran PDF (opsional, maks. 20 MB)</span><input type="file" accept="application/pdf,.pdf" onChange={(event) => setPdfFile(event.target.files?.[0] || null)} /><small className="upload-hint">{pdfFile?.name || 'PDF akan disimpan bersama catatan impor.'}</small></label>
      <div className="modal-note import-template-note">
        <div><strong>Kolom Excel</strong><span>SKU, Nama Barang, Brand, Kategori, Harga Beli, Harga Jual, Stok Minimum, Satuan, Stok.</span></div>
        <a className="text-link" href="/api/products/import/template">Unduh template Excel <Icon name="arrow" size={14} /></a>
      </div>
      {data.product_imports.length > 0 && <div className="import-history">
        <strong>Riwayat impor terbaru</strong>
        {data.product_imports.map((item) => <div className="import-history-row" key={item.id}>
          <span>{item.excel_name}<small>{dateLabel(String(item.created_at).slice(0, 10))} · {item.created_count} baru, {item.updated_count} diperbarui</small></span>
          <div><a href={`/api/products/imports/${item.id}/file/excel`}>Excel</a>{item.pdf_path && <a href={`/api/products/imports/${item.id}/file/pdf`} target="_blank" rel="noreferrer">PDF</a>}</div>
        </div>)}
      </div>}
      <div className="modal-actions"><button type="button" className="button button-outline" onClick={close}>Batal</button><button className="button button-primary" disabled={busy || !excelFile}><Icon name="upload" size={15} />{busy ? 'Mengimpor...' : 'Unggah & Import'}</button></div>
    </form>
  </Modal>
}

function TransactionImportModal({ data, busy, close, onPreview, onImport }) {
  const [excelFile, setExcelFile] = useState(null)
  const [pdfFile, setPdfFile] = useState(null)
  const [preview, setPreview] = useState(null)
  const formData = () => {
    const form = new FormData()
    if (excelFile) form.append('excel', excelFile)
    if (pdfFile) form.append('pdf', pdfFile)
    return form
  }
  const showPreview = async (event) => {
    event.preventDefault()
    const result = await onPreview(formData())
    if (result) setPreview(result)
  }

  return <Modal title="Impor Riwayat Penjualan" onClose={close} wide>
    <form className="modal-form" onSubmit={showPreview}>
      <label className="field"><span>File Excel (.xlsx atau .xls, maks. 20 MB)</span><input type="file" accept=".xlsx,.xls,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel" onChange={(event) => { setExcelFile(event.target.files?.[0] || null); setPreview(null) }} /><small className="upload-hint">{excelFile?.name || 'Satu baris untuk setiap barang; header invoice diulang untuk setiap baris.'}</small></label>
      <label className="field"><span>File PDF teks (maks. 20 MB)</span><input type="file" accept="application/pdf,.pdf" onChange={(event) => { setPdfFile(event.target.files?.[0] || null); setPreview(null) }} /><small className="upload-hint">{pdfFile?.name || 'Gunakan PDF digital yang teksnya dapat dipilih, sesuai template.'}</small></label>
      <div className="modal-note import-template-note">
        <div><strong>Kolom Excel</strong><span>No. Invoice, Tanggal (YYYY-MM-DD), Nama Pelanggan, Metode Pembayaran, Uang Diterima, SKU, Jumlah, Harga Satuan. Ulangi kolom invoice pada tiap baris barang.</span></div>
        <div className="import-template-links"><a className="text-link" href="/api/transactions/import/template/excel">Template Excel <Icon name="arrow" size={14} /></a><a className="text-link" href="/api/transactions/import/template/pdf">Template PDF <Icon name="arrow" size={14} /></a></div>
      </div>
      <div className="modal-note"><Icon name="alert" size={16} />Impor hanya menambahkan riwayat penjualan, tidak mengubah stok. Jika invoice yang sama ada di Excel dan PDF, data akan digabung dan diperiksa agar tidak tercatat dua kali.</div>
      {preview && <section className="transaction-import-preview">
        <div className="transaction-import-summary"><strong>{preview.transactions_count} transaksi siap diimpor</strong><span>Total {money(preview.total)}</span></div>
        <div className="table-scroll"><table><thead><tr><th>NO. INVOICE</th><th>TANGGAL</th><th>PELANGGAN</th><th>ITEM</th><th>TOTAL</th></tr></thead><tbody>
          {preview.transactions.slice(0, 10).map((transaction) => <tr key={transaction.invoice_number}><td>{transaction.invoice_number}</td><td>{dateLabel(transaction.transaction_date)}</td><td>{transaction.customer_name || 'Pelanggan umum'}</td><td>{transaction.items.length}</td><td>{money(transaction.total)}</td></tr>)}
        </tbody></table></div>
        {preview.transactions_count > 10 && <small className="upload-hint">Pratinjau menampilkan 10 dari {preview.transactions_count} transaksi.</small>}
      </section>}
      {data.transaction_imports.length > 0 && <div className="import-history">
        <strong>Riwayat impor terbaru</strong>
        {data.transaction_imports.map((item) => <div className="import-history-row" key={item.id}>
          <span>{item.excel_name || item.pdf_name}<small>{dateLabel(String(item.created_at).slice(0, 10))} · {item.transactions_count} transaksi</small></span>
          <div>{item.excel_path && <a href={`/api/transactions/imports/${item.id}/file/excel`}>Excel</a>}{item.pdf_path && <a href={`/api/transactions/imports/${item.id}/file/pdf`} target="_blank" rel="noreferrer">PDF</a>}</div>
        </div>)}
      </div>}
      <div className="modal-actions"><button type="button" className="button button-outline" onClick={close}>Batal</button>{preview ? <><button type="button" className="button button-outline" onClick={() => setPreview(null)}>Pilih ulang</button><button type="button" className="button button-primary" disabled={busy} onClick={() => onImport(formData())}><Icon name="check" size={15} />{busy ? 'Menyimpan...' : `Simpan ${preview.transactions_count} Transaksi`}</button></> : <button className="button button-primary" disabled={busy || (!excelFile && !pdfFile)}><Icon name="upload" size={15} />{busy ? 'Membaca file...' : 'Tampilkan Pratinjau'}</button>}</div>
    </form>
  </Modal>
}

function PaymentImportModal({ data, busy, close, onPreview, onImport }) {
  const [excelFile, setExcelFile] = useState(null)
  const [pdfFile, setPdfFile] = useState(null)
  const [preview, setPreview] = useState(null)
  const formData = () => {
    const form = new FormData()
    if (excelFile) form.append('excel', excelFile)
    if (pdfFile) form.append('pdf', pdfFile)
    return form
  }
  const showPreview = async (event) => {
    event.preventDefault()
    const result = await onPreview(formData())
    if (result) setPreview(result)
  }

  return <Modal title="Impor Pembayaran Invoice" onClose={close} wide>
    <form className="modal-form" onSubmit={showPreview}>
      <label className="field"><span>File Excel (.xlsx atau .xls, maks. 20 MB)</span><input type="file" accept=".xlsx,.xls,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel" onChange={(event) => { setExcelFile(event.target.files?.[0] || null); setPreview(null) }} /><small className="upload-hint">{excelFile?.name || 'Kolom: Brand, No.Invoice, Tanggal Bayar, Jumlah.'}</small></label>
      <label className="field"><span>File PDF teks (maks. 20 MB)</span><input type="file" accept="application/pdf,.pdf" onChange={(event) => { setPdfFile(event.target.files?.[0] || null); setPreview(null) }} /><small className="upload-hint">{pdfFile?.name || 'PDF digital dengan teks yang dapat dipilih; PDF scan tidak didukung.'}</small></label>
      <div className="modal-note import-template-note">
        <div><strong>Format file</strong><span>Satu baris/blok untuk setiap pembayaran. Invoice harus berupa invoice pembelian yang sudah tercatat. Brand hanya disimpan sebagai teks.</span></div>
        <div className="import-template-links"><a className="text-link" href="/api/payments/import/template/excel">Template Excel <Icon name="arrow" size={14} /></a><a className="text-link" href="/api/payments/import/template/pdf">Template PDF <Icon name="arrow" size={14} /></a></div>
      </div>
      {preview && <section className="transaction-import-preview">
        <div className="transaction-import-summary"><strong>{preview.payments_count} pembayaran siap diimpor</strong><span>Total {money(preview.total)}</span></div>
        <div className="table-scroll"><table><thead><tr><th>BRAND</th><th>NO. INVOICE</th><th>TANGGAL BAYAR</th><th>JUMLAH</th><th>SISA SETELAH BAYAR</th></tr></thead><tbody>
          {preview.payments.slice(0, 10).map((payment, index) => <tr key={`${payment.invoice_number}-${payment.payment_date}-${index}`}><td>{payment.brand}</td><td>{payment.invoice_number}</td><td>{dateLabel(payment.payment_date)}</td><td>{money(payment.amount)}</td><td>{money(payment.remaining_after)}</td></tr>)}
        </tbody></table></div>
        {preview.payments_count > 10 && <small className="upload-hint">Pratinjau menampilkan 10 dari {preview.payments_count} pembayaran.</small>}
      </section>}
      {data.payment_imports.length > 0 && <div className="import-history">
        <strong>Riwayat impor pembayaran terbaru</strong>
        {data.payment_imports.map((item) => <div className="import-history-row" key={item.id}>
          <span>{item.excel_name || item.pdf_name}<small>{dateLabel(String(item.created_at).slice(0, 10))} · {item.payments_count} pembayaran</small></span>
          <div>{item.excel_path && <a href={`/api/payments/imports/${item.id}/file/excel`}>Excel</a>}{item.pdf_path && <a href={`/api/payments/imports/${item.id}/file/pdf`} target="_blank" rel="noreferrer">PDF</a>}</div>
        </div>)}
      </div>}
      <div className="modal-actions"><button type="button" className="button button-outline" onClick={close}>Batal</button>{preview ? <><button type="button" className="button button-outline" onClick={() => setPreview(null)}>Pilih ulang</button><button type="button" className="button button-primary" disabled={busy} onClick={() => onImport(formData())}><Icon name="check" size={15} />{busy ? 'Menyimpan...' : `Simpan ${preview.payments_count} Pembayaran`}</button></> : <button className="button button-primary" disabled={busy || (!excelFile && !pdfFile)}><Icon name="upload" size={15} />{busy ? 'Membaca file...' : 'Tampilkan Pratinjau'}</button>}</div>
    </form>
  </Modal>
}

function BrandModal({ brand, busy, close, act }) {
  const [name, setName] = useState(brand?.name || '')
  return <Modal title={brand ? 'Edit Brand' : 'Tambah Brand'} onClose={close}><form className="modal-form" onSubmit={(event) => { event.preventDefault(); act(() => request('/brands', { method: 'POST', body: JSON.stringify({ name, id: brand?.id }) }), brand ? 'Brand berhasil diperbarui.' : 'Brand berhasil ditambahkan.') }}><label className="field"><span>Nama Brand <b>*</b></span><input autoFocus required value={name} onChange={(event) => setName(event.target.value)} placeholder="Masukkan nama brand" /></label><div className="modal-actions"><button type="button" className="button button-outline" onClick={close}>Batal</button><button className="button button-primary" disabled={busy}>{busy ? 'Menyimpan...' : 'Simpan Brand'}</button></div></form></Modal>
}

function AdjustmentModal({ product, busy, close, act }) {
  const [quantity, setQuantity] = useState('')
  const [note, setNote] = useState('')
  const next = Number(product.stock) + Number(quantity || 0)
  return <Modal title="Penyesuaian Stok" onClose={close}><form className="modal-form" onSubmit={(event) => { event.preventDefault(); act(() => request('/stock-adjustments', { method: 'POST', body: JSON.stringify({ product_id: product.id, quantity: Number(quantity), note }) }), 'Stok berhasil disesuaikan.') }}><div className="adjust-product"><ProductThumb product={product} /><div><strong>{product.name}</strong><span>{product.sku} · Stok saat ini: {product.stock} {product.unit}</span></div></div><label className="field"><span>Perubahan jumlah <b>*</b></span><input type="number" required value={quantity} onChange={(event) => setQuantity(event.target.value)} placeholder="Gunakan + untuk menambah, - untuk mengurangi" /></label><p className="adjust-preview">Stok setelah penyesuaian <strong className={next < 0 ? 'stock-low' : ''}>{next} {product.unit}</strong></p><label className="field"><span>Catatan <b>*</b></span><input required value={note} onChange={(event) => setNote(event.target.value)} placeholder="Contoh: Stok opname" /></label><div className="modal-actions"><button type="button" className="button button-outline" onClick={close}>Batal</button><button className="button button-primary" disabled={busy || !quantity || next < 0}>{busy ? 'Menyimpan...' : 'Simpan Penyesuaian'}</button></div></form></Modal>
}

function UserModal({ busy, close, act }) {
  const [form, setForm] = useState({ name: '', email: '', password: '' })
  const update = (key, value) => setForm((current) => ({ ...current, [key]: value }))
  return <Modal title="Tambah User Admin" onClose={close}><form className="modal-form" onSubmit={(event) => { event.preventDefault(); act(() => request('/users', { method: 'POST', body: JSON.stringify(form) }), 'User Admin berhasil ditambahkan.') }}><label className="field"><span>Nama Lengkap <b>*</b></span><input required value={form.name} onChange={(event) => update('name', event.target.value)} /></label><label className="field"><span>Email <b>*</b></span><input type="email" required value={form.email} onChange={(event) => update('email', event.target.value)} /></label><label className="field"><span>Kata Sandi <b>*</b></span><input type="password" minLength="6" required value={form.password} onChange={(event) => update('password', event.target.value)} /></label><div className="modal-note"><Icon name="users" size={16} />Role otomatis menjadi User Admin. Akun Super Admin memakai email khusus.</div><div className="modal-actions"><button type="button" className="button button-outline" onClick={close}>Batal</button><button className="button button-primary" disabled={busy}>{busy ? 'Menyimpan...' : 'Buat Akun'}</button></div></form></Modal>
}

function PaymentModal({ transaction, busy, close, act }) {
  const [form, setForm] = useState({ amount: '', payment_date: today(), method: transaction.payment_method || 'Tunai' })
  const remaining = Math.max(Number(transaction.total) - Number(transaction.amount_paid), 0)
  return <Modal title="Tambah Pembayaran" onClose={close}><form className="modal-form" onSubmit={(event) => { event.preventDefault(); act(() => request(`/transactions/${transaction.id}/payments`, { method: 'POST', body: JSON.stringify(form) }), 'Pembayaran berhasil dicatat.') }}><div className="payment-due"><span>Sisa pembayaran</span><strong>{money(remaining)}</strong><small>{transaction.invoice_number}</small></div><label className="field"><span>Jumlah Pembayaran <b>*</b></span><input type="number" min="1" max={transaction.type === 'purchase' ? remaining : undefined} required value={form.amount} onChange={(event) => setForm({ ...form, amount: event.target.value })} /></label><label className="field"><span>Tanggal Pembayaran <b>*</b></span><input type="date" required value={form.payment_date} onChange={(event) => setForm({ ...form, payment_date: event.target.value })} /></label><label className="field"><span>Metode Pembayaran</span><select value={form.method} onChange={(event) => setForm({ ...form, method: event.target.value })}>{['Tunai', 'Transfer', 'QRIS', 'Debit', 'Kredit'].map((item) => <option key={item}>{item}</option>)}</select></label><div className="modal-actions"><button type="button" className="button button-outline" onClick={close}>Batal</button><button className="button button-primary" disabled={busy || !form.amount}>{busy ? 'Menyimpan...' : 'Simpan Pembayaran'}</button></div></form></Modal>
}

function TransactionDetail({ transaction, close }) {
  const status = transaction.cancelled ? 'Dibatalkan' : transaction.status
  const items = transaction.items || []
  const ownerLabel = transaction.type === 'sale' ? transaction.brand_name ? 'BRAND' : 'PELANGGAN' : 'SUPPLIER'
  const ownerName = transaction.type === 'sale' ? transaction.brand_name || transaction.customer_name || 'Pelanggan umum' : transaction.supplier_name

  return <Modal title="Detail Transaksi" onClose={close} wide>
    <div className="invoice-paper">
      <div className="invoice-brand">
        <div className="brand-mark">I<span>.</span></div>
        <div><strong>IQNET<span>SPORT</span></strong><small>SPORTS STORE POS</small></div>
        <PaymentBadge status={status} />
      </div>
      <div className="invoice-info">
        <div><span>NO. INVOICE</span><strong>{transaction.invoice_number}</strong></div>
        <div><span>TANGGAL TRANSAKSI</span><strong>{dateLabel(transaction.transaction_date)}</strong></div>
        <div><span>{ownerLabel}</span><strong>{ownerName}</strong></div>
      </div>
      <div className="table-scroll invoice-table"><table>
        <thead><tr><th>BARANG</th><th>QTY</th><th>HARGA</th><th>SUBTOTAL</th></tr></thead>
        <tbody>{items.map((item) => <tr key={item.id}><td><strong className="table-primary">{item.product_name}</strong><span className="stock-min">{item.brand_name || ''}</span></td><td>{item.quantity}</td><td>{money(item.unit_price)}</td><td><strong>{money(item.subtotal)}</strong></td></tr>)}{!items.length && transaction.brand_name && <tr><td colSpan={4}>Data sumber hanya mencatat brand dan jumlah total; rincian barang tidak tersedia.</td></tr>}</tbody>
      </table></div>
      <div className="invoice-totals">
        <div><span>Total Transaksi</span><strong>{money(transaction.total)}</strong></div>
        <div><span>Total Dibayar</span><strong>{money(transaction.amount_paid)}</strong></div>
        <div className="invoice-total"><span>Sisa Pembayaran</span><strong>{money(Math.max(Number(transaction.total) - Number(transaction.amount_paid), 0))}</strong></div>
      </div>
      {transaction.type === 'sale' && <div className="invoice-totals">
        <div><span>Uang Diterima</span><strong>{money(transaction.cash_received ?? transaction.amount_paid)}</strong></div>
        <div><span>Kembalian</span><strong>{money(transaction.change_amount || 0)}</strong></div>
      </div>}
      <div className="payment-history">
        <strong>Riwayat Pembayaran</strong>
        {(transaction.payments || []).length ? transaction.payments.map((payment) => <div key={payment.id}><span>{payment.brand_name ? `${payment.brand_name} · ` : ''}{dateLabel(payment.payment_date)} · {payment.method || '—'}</span><strong>{money(payment.amount)}</strong></div>) : <span className="stock-min">Belum ada pembayaran.</span>}
      </div>
      <div className="invoice-footer">Terima kasih telah berbelanja di IQNETSPORT.</div>
    </div>
    <div className="modal-actions no-print"><button className="button button-outline" onClick={close}>Tutup</button><button className="button button-primary" onClick={() => window.print()}><Icon name="printer" size={16} />Cetak Invoice</button></div>
  </Modal>
}

export default App
