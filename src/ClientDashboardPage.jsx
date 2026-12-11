import {
  ArrowDownToLine,
  ArrowLeft,
  ArrowRight,
  BookOpen,
  ChevronDown,
  ChevronRight,
  CircleHelp,
  Check,
  Cloud,
  Copy,
  CreditCard,
  Eye,
  FileText,
  Gauge,
  HardDrive,
  LayoutDashboard,
  LifeBuoy,
  LogOut,
  Mail,
  Menu,
  Newspaper,
  PackagePlus,
  RefreshCw,
  Search,
  ShoppingCart,
  Settings2,
  ShieldCheck,
  Trash2,
  UserRound,
  Wallet,
  Quote,
  X,
} from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { marked } from 'marked'
import DOMPurify from 'dompurify'
import { NotificationBell, useNotifications } from './notifications.jsx'
import QRCode from 'qrcode'
import { getPaymentGuide, guideMethodLabels } from './paymentGuides'

const countryCodes = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW'.split(' ')
const countryNames = new Intl.DisplayNames(['id'], { type: 'region' })
const countryOptions = countryCodes
  .map((code) => ({ code, name: countryNames.of(code) || code }))
  .sort((a, b) => a.code === 'ID' ? -1 : b.code === 'ID' ? 1 : a.name.localeCompare(b.name, 'id'))

const dashboardMenuItems = [
  { id: 'dashboard', label: 'Ringkasan', icon: LayoutDashboard },
  { id: 'orders', label: 'Order', icon: ShoppingCart },
  { id: 'support', label: 'Dukungan', icon: LifeBuoy },
  { id: 'services', label: 'Layanan', icon: PackagePlus },
  { id: 'storage', label: 'Storage', icon: HardDrive },
  { id: 'invoices', label: 'Tagihan', icon: FileText },
  { id: 'emails', label: 'Email', icon: Mail },
  { id: 'wallet', label: 'Dompet', icon: Wallet },
  { id: 'news', label: 'Berita', icon: Newspaper },
  { id: 'knowledge-base', label: 'Pusat Bantuan', icon: BookOpen },
]

function formatCompactPrice(price) {
  const amount = typeof price === 'number' ? price : Number(price)
  if (!Number.isFinite(amount)) return '-'

  if (amount >= 1_000_000) {
    return `${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 1 }).format(amount / 1_000_000)} jt`
  }
  if (amount >= 1_000) {
    return `${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 1 }).format(amount / 1_000)} rb`
  }
  return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(amount)
}

// Tombol sementara untuk uji: buka halaman simulasi pembayaran Komerce.
function komercePaymentUrl(value) {
  try {
    const url = new URL(value)
    return url.protocol === 'https:' && url.hostname.endsWith('.komerce.my.id') ? url.href : ''
  } catch {
    return ''
  }
}

const VA_ACCOUNT_NAME = 'PT Sangatta Cloud Media'

function CopyVaButton({ value }) {
  const [copied, setCopied] = useState(false)
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(value)
      setCopied(true)
      setTimeout(() => setCopied(false), 1500)
    } catch {
      setCopied(false)
    }
  }
  return (
    <button className="dashboard-copy-button" type="button" onClick={copy} aria-label="Salin nomor VA" title={copied ? 'Tersalin' : 'Salin nomor VA'}>
      {copied ? <Check size={16} /> : <Copy size={16} />}
    </button>
  )
}

function QrisPanel({ payment }) {
  const [image, setImage] = useState('')
  useEffect(() => {
    let active = true
    QRCode.toDataURL(payment.qris_string, { width: 320, margin: 1, errorCorrectionLevel: 'M' })
      .then((url) => { if (active) setImage(url) })
      .catch(() => { if (active) setImage('') })
    return () => { active = false }
  }, [payment.qris_string])
  return (
    <div className="dashboard-payment-va dashboard-payment-qris">
      <div>
        <small>Pembayaran QRIS</small>
        <small>Nominal yang harus dibayar</small>
        <b>{formatFullPrice(payment.amount, 'IDR')}</b>
        <small>Pindai dengan aplikasi bank atau e-wallet apa pun. Bayar sesuai nominal persis{payment.payment_type === 'gopay' ? ', termasuk kode unik di belakang' : ', termasuk angka unik di belakang'}.</small>
        {payment.expired_at && <small>Berlaku hingga {payment.expired_at}</small>}
      </div>
      {image ? <img className="dashboard-qris-code" src={image} alt="Kode QRIS" /> : <span>Membuat kode QR...</span>}
    </div>
  )
}

function PaymentGuide({ bankCode }) {
  const guide = getPaymentGuide(bankCode)
  const [tab, setTab] = useState(0)
  if (!guide) return null
  const active = guide.methods[tab] || guide.methods[0]
  return (
    <div className="dashboard-payment-guide">
      <div className="dashboard-payment-guide-notice">
        <strong>Waspada Penipuan</strong>
        <p>Pastikan nama merchant, nominal pembayaran, dan detail lainnya sudah benar. Selalu periksa sebelum melanjutkan pembayaran.</p>
      </div>
      <div className="dashboard-payment-guide-tabs" role="tablist">
        {guide.methods.map((item, index) => (
          <button key={item.method} type="button" role="tab" aria-selected={index === tab} className={index === tab ? 'is-active' : ''} onClick={() => setTab(index)}>{guideMethodLabels[item.method] || item.method}</button>
        ))}
      </div>
      {active.steps.map((step) => (
        <div className="dashboard-payment-guide-step" key={step.title}>
          <strong>{step.title}</strong>
          <ol>{step.content.map((line) => <li key={line}>{line}</li>)}</ol>
        </div>
      ))}
    </div>
  )
}

function formatFullPrice(amount, currency) {
  const value = typeof amount === 'number' ? amount : Number(amount)
  if (!Number.isFinite(value)) return '-'
  const formatted = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(value)
  return currency === 'IDR' ? `Rp ${formatted},-` : `${currency} ${formatted}`
}

function formatInvoiceDate(value) {
  if (!value) return '-'
  const date = new Date(String(value).replace(' ', 'T'))
  if (Number.isNaN(date.getTime())) return value
  return new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(date)
}

function formatArticleDate(value) {
  if (!value) return ''
  const date = new Date(`${String(value).replace(' ', 'T')}Z`)
  if (Number.isNaN(date.getTime())) return value
  return new Intl.DateTimeFormat('id-ID', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(date)
}

function formatEmailDate(value) {
  if (!value) return '-'
  const date = new Date(String(value).replace(' ', 'T'))
  if (Number.isNaN(date.getTime())) return value
  return new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(date)
}

function invoiceStatusDisplay(status) {
  switch (String(status || '').toLowerCase()) {
    case 'paid':
    case 'lunas':
      return { label: 'Lunas', tone: 'status-paid' }
    case 'refunded':
      return { label: 'Dikembalikan', tone: 'status-closed' }
    case 'canceled':
    case 'cancelled':
    case 'dibatalkan':
      return { label: 'Dibatalkan', tone: 'status-closed' }
    default:
      return { label: 'Menunggu', tone: 'status-pending' }
  }
}

const QRIS_LOGO_URL = 'https://upload.wikimedia.org/wikipedia/commons/a/a2/Logo_QRIS.svg'
const VA_FEE = 4440

function transactionFee(paymentMethod, subtotal) {
  const amount = Number(subtotal)
  if (!paymentMethod || !Number.isFinite(amount) || amount <= 0) return 0
  if (paymentMethod.startsWith('va:')) return VA_FEE
  if (paymentMethod === 'gopay:') return 0
  if (paymentMethod.startsWith('qris:')) {
    const mdr = amount > 100000 ? amount * 0.007 : 0
    return Math.round(mdr + amount * 0.0029)
  }
  return 0
}

function groupCartItems(items) {
  const groups = new Map()
  for (const item of items) {
    const key = `${item.product_id}|${item.period}`
    const group = groups.get(key)
    const lineTotal = Number(item.total ?? item.price) || 0
    if (group) {
      group.count += 1
      group.total += lineTotal
      group.lastId = item.id
    } else {
      groups.set(key, { ...item, key, count: 1, total: lineTotal, lastId: item.id })
    }
  }
  return [...groups.values()]
}

const isMacPlatform = typeof navigator !== 'undefined'
  && /mac|iphone|ipad/i.test(`${navigator.platform || ''} ${navigator.userAgent || ''}`)

const periodLabels = { '1M': 'Bulanan', '30D': 'Bulanan', '1Y': 'Tahunan' }

function servicePeriodParts(period) {
  const match = typeof period === 'string' ? period.match(/^(\d+)([DWMY])$/i) : null
  if (!match) return null
  const units = { Y: 'tahun', M: 'bulan', W: 'pekan', D: 'hari' }
  const unit = units[match[2].toUpperCase()]
  if (!unit) return null
  const count = parseInt(match[1], 10)
  return count > 1 ? `${count} ${unit}` : unit
}

function formatServicePeriod(period) {
  const label = servicePeriodParts(period)
  return label ? `/${label}` : ''
}

function servicePeriodLabel(period) {
  return servicePeriodParts(period) || ''
}

function isServiceOrderActive(order) {
  const status = String(order?.status || '').toLowerCase()
  if (!['active', 'paid'].includes(status)) return false
  if (!order?.expires_at) return true
  const expiry = new Date(String(order.expires_at).replace(' ', 'T')).getTime()
  if (!Number.isFinite(expiry)) return true
  const startOfToday = new Date()
  startOfToday.setHours(0, 0, 0, 0)
  return expiry >= startOfToday.getTime()
}

function formatStorageBytes(value) {
  const bytes = Number(value)
  if (!Number.isFinite(bytes) || bytes < 0) return '-'
  const units = [['TB', 1099511627776], ['GB', 1073741824], ['MB', 1048576], ['KB', 1024]]
  for (const [unit, size] of units) {
    if (bytes >= size) return `${(bytes / size).toFixed(bytes >= size * 10 ? 0 : 1)} ${unit}`
  }
  return `${bytes} B`
}

function formatRelativeTime(value) {
  const date = value ? new Date(`${String(value).replace(' ', 'T')}Z`) : null
  if (!date || Number.isNaN(date.getTime())) return value || '-'
  const seconds = Math.max(0, Math.round((Date.now() - date.getTime()) / 1000))
  const units = [['hari', 86400], ['jam', 3600], ['menit', 60]]
  for (const [label, size] of units) {
    if (seconds >= size) return `${Math.floor(seconds / size)} ${label} lalu`
  }
  return 'Baru saja'
}

function ClientDashboardPage({ initialPage }) {
  const [menuOpen, setMenuOpen] = useState(false)
  const [notice, setNotice] = useState('')
  const [activePage, setActivePage] = useState(() => initialPage || (window.location.hash === '#profile' || window.location.hash.startsWith('#ticket-') ? (window.location.hash === '#profile' ? 'profile' : 'support') : 'dashboard'))
  const [invoiceFilter, setInvoiceFilter] = useState('Menunggu')
  const [articleQuery, setArticleQuery] = useState('')
  const [searchQuery, setSearchQuery] = useState('')
  const [searchOpen, setSearchOpen] = useState(false)
  const [searchRequested, setSearchRequested] = useState(false)
  const searchInputRef = useRef(null)
  const [accountMenuOpen, setAccountMenuOpen] = useState(false)
  const [profileTab, setProfileTab] = useState('details')
  const [authState, setAuthState] = useState('loading')
  const [authError, setAuthError] = useState('')
  const [csrfToken, setCsrfToken] = useState('')
  const [client, setClient] = useState({})
  const [profile, setProfile] = useState(null)
  const [profileState, setProfileState] = useState('idle')
  const [profileError, setProfileError] = useState('')
  const [profileLoadAttempt, setProfileLoadAttempt] = useState(0)
  const [isSavingProfile, setIsSavingProfile] = useState(false)
  const [isChangingPassword, setIsChangingPassword] = useState(false)
  const [isLoggingOut, setIsLoggingOut] = useState(false)
  const [serviceOrders, setServiceOrders] = useState([])
  const [serviceState, setServiceState] = useState('idle')
  const [serviceError, setServiceError] = useState('')
  const [serviceLoadAttempt, setServiceLoadAttempt] = useState(0)
  const [servicePage, setServicePage] = useState(1)
  const [serviceDetail, setServiceDetail] = useState(null)
  const [invoiceRecords, setInvoiceRecords] = useState([])
  const [invoiceState, setInvoiceState] = useState('idle')
  const [invoiceError, setInvoiceError] = useState('')
  const [invoiceLoadAttempt, setInvoiceLoadAttempt] = useState(0)
  const [invoicePage, setInvoicePage] = useState(1)
  const [wallet, setWallet] = useState({ status: 'idle', balance: null, currency: 'IDR', transactions: [], error: '' })
  const [walletLoadAttempt, setWalletLoadAttempt] = useState(0)
  const [topupOpen, setTopupOpen] = useState(false)
  const [topupAmount, setTopupAmount] = useState('')
  const [topupMethod, setTopupMethod] = useState('')
  const [topupError, setTopupError] = useState('')
  const [isTopupBusy, setIsTopupBusy] = useState(false)
  const [balancePayError, setBalancePayError] = useState('')
  const [balancePayOpen, setBalancePayOpen] = useState(false)
  const [isBalancePayBusy, setIsBalancePayBusy] = useState(false)
  const [checkoutBalanceOpen, setCheckoutBalanceOpen] = useState(false)
  const [checkoutBalancePassword, setCheckoutBalancePassword] = useState('')
  const [checkoutBalanceError, setCheckoutBalanceError] = useState('')
  const [isCheckoutBalanceBusy, setIsCheckoutBalanceBusy] = useState(false)
  const [orderProducts, setOrderProducts] = useState([])
  const [orderCategories, setOrderCategories] = useState([])
  const [selectedOrderCategory, setSelectedOrderCategory] = useState(null)
  const [selectedProductId, setSelectedProductId] = useState(null)
  const [selectedPeriod, setSelectedPeriod] = useState(null)
  const [orderDeepLink] = useState(() => {
    const params = new URLSearchParams(window.location.search)
    return { plan: params.get('plan'), billing: params.get('billing') }
  })
  const orderDeepLinkApplied = useRef(false)
  const [cart, setCart] = useState({ items: [], total: 0, currency: 'IDR' })
  const [cartOpen, setCartOpen] = useState(false)
  const [cartError, setCartError] = useState('')
  const [paymentMethods, setPaymentMethods] = useState({ status: 'idle', items: [], error: '' })
  const [paymentMethod, setPaymentMethod] = useState('')
  const [checkoutError, setCheckoutError] = useState('')
  const [isPaying, setIsPaying] = useState(false)
  const [paymentResult, setPaymentResult] = useState(null)
  const [paymentStatus, setPaymentStatus] = useState({ state: 'idle', data: null, error: '' })
  const [statusCooldown, setStatusCooldown] = useState(false)
  const [invoicePayModal, setInvoicePayModal] = useState(null)
  const [invoicePayMethod, setInvoicePayMethod] = useState('')
  const [invoicePayError, setInvoicePayError] = useState('')
  const [isPayingInvoice, setIsPayingInvoice] = useState(false)
  const [isCheckingInvoicePayment, setIsCheckingInvoicePayment] = useState(false)
  const [periodConflict, setPeriodConflict] = useState(null)
  const [cancelOpen, setCancelOpen] = useState(false)
  const [cancelReason, setCancelReason] = useState('')
  const [cancelOther, setCancelOther] = useState('')
  const [cancelError, setCancelError] = useState('')
  const [isCancelling, setIsCancelling] = useState(false)
  const [isCartBusy, setIsCartBusy] = useState(false)
  const [orderSlide, setOrderSlide] = useState('next')
  const [orderCurrency, setOrderCurrency] = useState('IDR')
  const [orderState, setOrderState] = useState('idle')
  const [orderError, setOrderError] = useState('')
  const [orderLoadAttempt, setOrderLoadAttempt] = useState(0)
  const [invoiceDetail, setInvoiceDetail] = useState(null)
  const [invoiceDetailState, setInvoiceDetailState] = useState('idle')
  const [invoiceDetailError, setInvoiceDetailError] = useState('')
  const [emailRecords, setEmailRecords] = useState([])
  const [emailState, setEmailState] = useState('idle')
  const [emailError, setEmailError] = useState('')
  const [emailLoadAttempt, setEmailLoadAttempt] = useState(0)
  const [selectedEmailId, setSelectedEmailId] = useState(null)
  const [emailDetail, setEmailDetail] = useState({ status: 'idle', data: null, error: '' })
  const [emailBusyId, setEmailBusyId] = useState('')
  const [emailDeleteTarget, setEmailDeleteTarget] = useState(null)
  const [isEmailDeleting, setIsEmailDeleting] = useState(false)
  const [emailViewOpen, setEmailViewOpen] = useState(false)
  const [isPdfDownloading, setIsPdfDownloading] = useState(false)
  const [ticketModalOpen, setTicketModalOpen] = useState(false)
  const [ticketRelOrder, setTicketRelOrder] = useState(null)
  const [helpdesks, setHelpdesks] = useState([])
  const [helpdeskState, setHelpdeskState] = useState('idle')
  const [isCreatingTicket, setIsCreatingTicket] = useState(false)
  const [activeTicketId, setActiveTicketId] = useState(() => (/^#ticket-[0-9]{1,18}$/.test(window.location.hash) ? window.location.hash.slice(8) : null))
  const [ticket, setTicket] = useState(null)
  const [ticketState, setTicketState] = useState('idle')
  const [ticketError, setTicketError] = useState('')
  const [replyOpen, setReplyOpen] = useState(false)
  const [replyText, setReplyText] = useState('')
  const [isReplying, setIsReplying] = useState(false)
  const [isClosingTicket, setIsClosingTicket] = useState(false)
  const [ticketList, setTicketList] = useState([])
  const [ticketListState, setTicketListState] = useState('idle')
  const [ticketListError, setTicketListError] = useState('')
  const [ticketListAttempt, setTicketListAttempt] = useState(0)
  const [newsItems, setNewsItems] = useState([])
  const [newsState, setNewsState] = useState('idle')
  const [newsError, setNewsError] = useState('')
  const [newsLoadAttempt, setNewsLoadAttempt] = useState(0)
  const [newsArticle, setNewsArticle] = useState(null)
  const [kbCategories, setKbCategories] = useState([])
  const [kbState, setKbState] = useState('idle')
  const [kbError, setKbError] = useState('')
  const [kbLoadAttempt, setKbLoadAttempt] = useState(0)
  const [kbArticleModal, setKbArticleModal] = useState({ status: 'idle', article: null, error: '' })
  const [storagePage, setStoragePage] = useState({ status: 'idle', url: '', error: '' })
  const [storagePageRetry, setStoragePageRetry] = useState(0)
  const [storagePlanOrder, setStoragePlanOrder] = useState(null)
  const [storageOptions, setStorageOptions] = useState({ status: 'idle', orders: [], error: '' })
  const [storagePlanBusy, setStoragePlanBusy] = useState(false)
  const [storagePlanNotice, setStoragePlanNotice] = useState('')
  const [renewTarget, setRenewTarget] = useState(null)
  const [renewData, setRenewData] = useState({ status: 'idle', data: null, error: '' })
  const [renewMonths, setRenewMonths] = useState(null)
  const [renewBusy, setRenewBusy] = useState(false)
  const [renewNotice, setRenewNotice] = useState('')
  const [bellOpen, setBellOpen] = useState(false)
  const activeTicketIdRef = useRef(activeTicketId)
  activeTicketIdRef.current = activeTicketId
  const notifications = useNotifications({
    enabled: authState === 'authenticated',
    csrfToken,
    onNew: (items) => {
      setTicketListAttempt((attempt) => attempt + 1)
      const openTicketId = activeTicketIdRef.current
      if (!openTicketId) return
      const related = items.filter((item) => String(item.ticketId) === String(openTicketId))
      if (related.length === 0) return
      if (related.some((item) => item.type === 'closed')) {
        setTicket((current) => (current ? { ...current, status: 'closed' } : current))
        setReplyOpen(false)
        setReplyText('')
      }
      fetch(`/api/fossbilling-auth.php?action=ticket&id=${encodeURIComponent(openTicketId)}`, { credentials: 'same-origin' })
        .then(async (response) => {
          const result = await response.json().catch(() => null)
          if (response.ok && result?.ticket && Array.isArray(result.ticket.messages) && String(activeTicketIdRef.current) === String(openTicketId)) {
            setTicket(result.ticket)
          }
        })
        .catch(() => {})
    },
  })

  const servicesPerPage = 7

  useEffect(() => {
    const controller = new AbortController()

    fetch('/api/fossbilling-auth.php?action=status', {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(async (response) => {
        const result = await response.json()
        if (!response.ok || typeof result.authenticated !== 'boolean' || typeof result.csrfToken !== 'string') {
          throw new Error(result.error || 'Sesi akun tidak dapat diverifikasi.')
        }
        if (!result.authenticated) {
          window.location.replace(`/login?next=${encodeURIComponent(window.location.pathname + window.location.search)}`)
          return
        }
        setClient(result.client || {})
        setCsrfToken(result.csrfToken)
        setAuthState('authenticated')
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setAuthError(error.message || 'Sesi akun tidak dapat diverifikasi.')
          setAuthState('error')
        }
      })

    return () => controller.abort()
  }, [])

  useEffect(() => {
    if (authState !== 'authenticated' || activePage !== 'profile') return undefined

    const controller = new AbortController()
    setProfileState('loading')
    setProfileError('')

    fetch('/api/fossbilling-auth.php?action=profile', {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(async (response) => {
        const result = await response.json()
        if (!response.ok || !result.profile || typeof result.profile !== 'object') {
          throw new Error(result.error || 'Profil tidak dapat dimuat.')
        }
        setProfile(result.profile)
        setProfileState('loaded')
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setProfileError(error.message || 'Profil tidak dapat dimuat.')
          setProfileState('error')
        }
      })

    return () => controller.abort()
  }, [activePage, authState, profileLoadAttempt])

  useEffect(() => {
    if (authState !== 'authenticated' || activePage !== 'support' || activeTicketId) return undefined

    const controller = new AbortController()
    setTicketListState('loading')
    setTicketListError('')

    fetch('/api/fossbilling-auth.php?action=tickets', {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result || !Array.isArray(result.tickets)) {
          throw new Error(result?.error || 'Daftar tiket tidak dapat dimuat.')
        }
        setTicketList(result.total === 0 ? [] : result.tickets)
        setTicketListState('loaded')
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setTicketListError(error.message || 'Daftar tiket tidak dapat dimuat.')
          setTicketListState('error')
        }
      })

    return () => controller.abort()
  }, [activePage, authState, activeTicketId, ticketListAttempt])

  useEffect(() => {
    if (authState !== 'authenticated' || activePage !== 'support' || !activeTicketId) return undefined

    const controller = new AbortController()
    setTicketState('loading')
    setTicketError('')

    fetch(`/api/fossbilling-auth.php?action=ticket&id=${encodeURIComponent(activeTicketId)}`, {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result?.ticket) {
          throw new Error(result?.error || 'Tiket tidak dapat dimuat.')
        }
        setTicket(result.ticket)
        setTicketState('loaded')
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setTicketError(error.message || 'Tiket tidak dapat dimuat.')
          setTicketState('error')
        }
      })

    return () => controller.abort()
  }, [activePage, authState, activeTicketId])

  useEffect(() => {
    if (authState !== 'authenticated' || activePage !== 'news') return undefined

    const controller = new AbortController()
    setNewsState('loading')
    setNewsError('')

    fetch('/api/content.php?action=news', {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result || !Array.isArray(result.news)) {
          throw new Error(result?.error || 'Berita tidak dapat dimuat.')
        }
        setNewsItems(result.news)
        setNewsState('loaded')
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setNewsError(error.message || 'Berita tidak dapat dimuat.')
          setNewsState('error')
        }
      })

    return () => controller.abort()
  }, [activePage, authState, newsLoadAttempt])

  useEffect(() => {
    if (authState !== 'authenticated' || activePage !== 'knowledge-base') return undefined

    const controller = new AbortController()
    setKbState('loading')
    setKbError('')

    fetch('/api/content.php?action=kb-categories&per_page=100', {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result || !Array.isArray(result.categories)) {
          throw new Error(result?.error || 'Artikel bantuan tidak dapat dimuat.')
        }
        setKbCategories(result.categories)
        setKbState('loaded')
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setKbError(error.message || 'Artikel bantuan tidak dapat dimuat.')
          setKbState('error')
        }
      })

    return () => controller.abort()
  }, [activePage, authState, kbLoadAttempt])

  useEffect(() => {
    if (!ticketModalOpen) return undefined

    const controller = new AbortController()
    setHelpdeskState('loading')

    fetch('/api/fossbilling-auth.php?action=helpdesks', {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result || !Array.isArray(result.helpdesks)) {
          throw new Error(result?.error || 'Helpdesk tidak dapat dimuat.')
        }
        setHelpdesks(result.helpdesks)
        setHelpdeskState('loaded')
      })
      .catch((error) => {
        if (error.name !== 'AbortError') setHelpdeskState('error')
      })

    return () => controller.abort()
  }, [ticketModalOpen])

  useEffect(() => {
    if (authState !== 'authenticated' || (!['dashboard', 'services', 'orders', 'checkout'].includes(activePage) && !searchRequested)) return undefined

    const controller = new AbortController()
    setServiceState('loading')
    setServiceError('')

    fetch('/api/fossbilling-auth.php?action=services', {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result || !Array.isArray(result.orders)) {
          throw new Error(result?.error || 'Daftar layanan tidak dapat dimuat.')
        }
        setServiceOrders(result.orders)
        setServicePage(1)
        setServiceState('loaded')
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setServiceError(error.message || 'Daftar layanan tidak dapat dimuat.')
          setServiceState('error')
        }
      })

    return () => controller.abort()
  }, [activePage, authState, serviceLoadAttempt, searchRequested])

  useEffect(() => {
    if (authState !== 'authenticated' || ((activePage !== 'invoices' && activePage !== 'dashboard') && !searchRequested)) return undefined

    const controller = new AbortController()
    setInvoiceState('loading')
    setInvoiceError('')

    fetch('/api/fossbilling-auth.php?action=invoices', {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result || !Array.isArray(result.invoices)) {
          throw new Error(result?.error || 'Daftar tagihan tidak dapat dimuat.')
        }
        setInvoiceRecords(result.invoices)
        setInvoiceState('loaded')
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setInvoiceError(error.message || 'Daftar tagihan tidak dapat dimuat.')
          setInvoiceState('error')
        }
      })

    return () => controller.abort()
  }, [activePage, authState, invoiceLoadAttempt, searchRequested])

  useEffect(() => {
    if (authState !== 'authenticated' || activePage !== 'emails') return undefined

    const controller = new AbortController()
    setEmailState('loading')
    setEmailError('')

    fetch('/api/fossbilling-auth.php?action=emails', {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result || !Array.isArray(result.emails)) {
          throw new Error(result?.error || 'Daftar email tidak dapat dimuat.')
        }
        setEmailRecords(result.emails)
        setEmailState('loaded')
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setEmailError(error.message || 'Daftar email tidak dapat dimuat.')
          setEmailState('error')
        }
      })

    return () => controller.abort()
  }, [activePage, authState, emailLoadAttempt])

  useEffect(() => {
    if (emailState !== 'loaded') return
    if (!emailRecords.some((email) => email.id === selectedEmailId)) {
      setSelectedEmailId(emailRecords[0]?.id ?? null)
    }
  }, [emailRecords, emailState, selectedEmailId])

  useEffect(() => {
    if (!selectedEmailId) {
      setEmailDetail({ status: 'idle', data: null, error: '' })
      return undefined
    }

    const controller = new AbortController()
    setEmailDetail({ status: 'loading', data: null, error: '' })

    fetch(`/api/fossbilling-auth.php?action=email&id=${encodeURIComponent(selectedEmailId)}`, {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result || !result.email || typeof result.email !== 'object') {
          throw new Error(result?.error || 'Isi email tidak dapat dimuat.')
        }
        setEmailDetail({ status: 'loaded', data: result.email, error: '' })
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setEmailDetail({ status: 'error', data: null, error: error.message || 'Isi email tidak dapat dimuat.' })
        }
      })

    return () => controller.abort()
  }, [selectedEmailId])

  useEffect(() => {
    if (authState !== 'authenticated') return undefined

    const controller = new AbortController()
    setWallet((current) => ({ ...current, status: 'loading', error: '' }))

    fetch('/api/fossbilling-auth.php?action=wallet', {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result || typeof result.balance !== 'number' || !Array.isArray(result.transactions)) {
          throw new Error(result?.error || 'Dompet tidak dapat dimuat.')
        }
        setWallet({
          status: 'loaded',
          balance: result.balance,
          currency: typeof result.currency === 'string' ? result.currency : 'IDR',
          transactions: result.transactions,
          error: '',
        })
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setWallet((current) => ({ ...current, status: 'error', error: error.message || 'Dompet tidak dapat dimuat.' }))
        }
      })

    return () => controller.abort()
  }, [authState, walletLoadAttempt])

  useEffect(() => {
    if (authState !== 'authenticated' || activePage !== 'orders' && activePage !== 'checkout') return undefined

    const controller = new AbortController()
    setOrderState('loading')
    setOrderError('')

    fetch('/api/pricing.php?scope=dashboard', { signal: controller.signal })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result || !Array.isArray(result.plans) || typeof result.currency !== 'string') {
          throw new Error(result?.error || 'Daftar produk tidak dapat dimuat.')
        }
        setOrderProducts(result.plans)
        setOrderCategories(Array.isArray(result.categories) ? result.categories : [])
        setOrderCurrency(result.currency)
        setOrderState('loaded')
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setOrderError(error.message || 'Daftar produk tidak dapat dimuat.')
          setOrderState('error')
        }
      })

    return () => controller.abort()
  }, [activePage, authState, orderLoadAttempt])

  useEffect(() => {
    if (orderDeepLinkApplied.current || orderState !== 'loaded' || !orderDeepLink.plan) return
    orderDeepLinkApplied.current = true
    const product = orderProducts.find((item) => String(item.id) === String(orderDeepLink.plan))
    if (!product) return
    setSelectedOrderCategory(product.category_id ?? null)
    setSelectedProductId(product.id)
    setSelectedPeriod(
      orderDeepLink.billing === 'yearly'
        ? (product.annual_period || '1Y')
        : orderDeepLink.billing === 'monthly'
          ? (product.monthly_period || '1M')
          : null,
    )
  }, [orderState, orderProducts, orderDeepLink])

  useEffect(() => {
    if (authState !== 'authenticated') return undefined

    const controller = new AbortController()
    fetch('/api/fossbilling-auth.php?action=cart', { credentials: 'same-origin', signal: controller.signal })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !Array.isArray(result?.cart?.items)) {
          throw new Error(result?.error || 'Keranjang tidak dapat dimuat.')
        }
        setCart(result.cart)
      })
      .catch((error) => {
        if (error.name !== 'AbortError') setCartError(error.message || 'Keranjang tidak dapat dimuat.')
      })

    return () => controller.abort()
  }, [authState])

  useEffect(() => {
    if (authState !== 'authenticated' || activePage !== 'checkout') return undefined

    const controller = new AbortController()
    fetch('/api/fossbilling-auth.php?action=cart', { credentials: 'same-origin', signal: controller.signal })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !Array.isArray(result?.cart?.items)) {
          throw new Error(result?.error || 'Keranjang tidak dapat dimuat.')
        }
        setCart(result.cart)
      })
      .catch((error) => {
        if (error.name !== 'AbortError') setCartError(error.message || 'Keranjang tidak dapat dimuat.')
      })

    return () => controller.abort()
  }, [authState, activePage])

  useEffect(() => {
    if ((activePage !== 'checkout' && !invoicePayModal && !topupOpen) || authState !== 'authenticated') return undefined
    const controller = new AbortController()
    setPaymentMethods({ status: 'loading', items: [], error: '' })
    fetch('/api/fossbilling-auth.php?action=payment-methods', { credentials: 'same-origin', signal: controller.signal })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !Array.isArray(result?.methods)) {
          throw new Error(result?.error || 'Metode pembayaran tidak dapat dimuat.')
        }
        setPaymentMethods({ status: 'ready', items: result.methods, error: '' })
      })
      .catch((error) => {
        if (error.name !== 'AbortError') setPaymentMethods({ status: 'error', items: [], error: error.message || 'Metode pembayaran tidak dapat dimuat.' })
      })

    return () => controller.abort()
  }, [activePage, authState, invoicePayModal, topupOpen])

  const updateCart = async (action, body) => {
    setIsCartBusy(true)
    setCartError('')
    try {
      const response = await fetch(`/api/fossbilling-auth.php?action=${action}`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify(body),
      })
      const result = await response.json().catch(() => null)
      if (response.status === 409 && result?.conflict) {
        return { ok: false, conflict: result.conflict }
      }
      if (response.status === 409 && result?.storage_change) {
        return { ok: false, storageChange: result.storage_change, error: result?.error || '' }
      }
      if (!response.ok || !Array.isArray(result?.cart?.items)) {
        throw new Error(result?.error || 'Keranjang tidak dapat diperbarui.')
      }
      setCart(result.cart)
      return { ok: true }
    } catch (error) {
      setCartError(error.message || 'Keranjang tidak dapat diperbarui.')
      return { ok: false }
    } finally {
      setIsCartBusy(false)
    }
  }

  const finishAddToCart = () => {
    setSelectedProductId(null)
    setSelectedPeriod(null)
    setNotice('')
    openPage('checkout')
  }

  const handleAddToCart = async (product) => {
    const result = await updateCart('cart-add', { product_id: String(product.id), period: selectedPeriod })
    if (result.ok) {
      finishAddToCart()
      return
    }
    if (result.conflict) {
      setPeriodConflict({ ...result.conflict, product })
      return
    }
    if (result.storageChange) {
      const change = result.storageChange
      const opened = change.order_id
        ? openStoragePlanByOrderId(change.order_id, change.order_title, result.error || '')
        : false
      if (opened) {
        setSelectedProductId(null)
        setSelectedPeriod(null)
      } else {
        setCartError(result.error || 'Paket storage ini satu kategori dengan paket yang sudah aktif.')
      }
    }
  }

  const handleReplacePeriod = async () => {
    if (!periodConflict) return
    const { product, new_period: newPeriod } = periodConflict
    setIsCartBusy(true)
    const result = await updateCart('cart-add', { product_id: String(product.id), period: newPeriod, replace: true })
    setIsCartBusy(false)
    if (result.ok) {
      setPeriodConflict(null)
      finishAddToCart()
    }
  }

  const handleEmailAction = async (action, email) => {
    setEmailBusyId(email.id)
    setNotice('')
    try {
      const response = await fetch(`/api/fossbilling-auth.php?action=${action}`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ id: email.id }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok) {
        throw new Error(result?.error || 'Permintaan tidak dapat diproses.')
      }
      if (action === 'email-resend') {
        setNotice(`Email "${email.subject || 'tanpa subjek'}" dikirim ulang.`)
      } else {
        setEmailRecords((current) => current.filter((item) => item.id !== email.id))
        setEmailDeleteTarget(null)
        setNotice('Email dihapus dari riwayat.')
      }
    } catch (error) {
      setNotice(error.message || 'Permintaan tidak dapat diproses.')
    } finally {
      setEmailBusyId('')
    }
  }

  const openPage = (page) => {
    setCartOpen(false)
    if (page === 'support') {
      setActiveTicketId(null)
      setTicket(null)
      setReplyOpen(false)
      setReplyText('')
      setTicketListAttempt((attempt) => attempt + 1)
    }
    setBellOpen(false)
    setServiceDetail(null)
    if (page !== 'news') setNewsArticle(null)
    if (page !== 'knowledge-base') setKbArticleModal({ status: 'idle', article: null, error: '' })
    setActivePage(page)
    setMenuOpen(false)
    setNotice('')
    window.scrollTo({ top: 0, behavior: 'smooth' })
  }

  const openInvoiceDetail = (invoice) => {
    setInvoiceDetailState('loading')
    setInvoiceDetailError('')
    setInvoiceDetail(null)
    fetch(`/api/fossbilling-auth.php?action=invoice&id=${encodeURIComponent(invoice.id)}`, { credentials: 'same-origin' })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result?.invoice) {
          throw new Error(result?.error || 'Rincian tagihan tidak dapat dimuat.')
        }
        setInvoiceDetail(result.invoice)
        setInvoiceDetailState('loaded')
      })
      .catch((error) => {
        setInvoiceDetailError(error.message || 'Rincian tagihan tidak dapat dimuat.')
        setInvoiceDetailState('error')
      })
  }

  const closeSearch = () => {
    setSearchOpen(false)
    setSearchQuery('')
    setSearchRequested(false)
  }

  const handleSearchServiceSelect = (order) => {
    closeSearch()
    openPage('services')
    setServiceDetail(order)
  }

  const handleSearchInvoiceSelect = (invoice) => {
    closeSearch()
    openPage('invoices')
    openInvoiceDetail(invoice)
  }

  const openNewsArticle = (item) => {
    const ref = { slug: item.slug || '', id: item.id }
    setNewsArticle({ status: 'loading', article: null, ref, error: '' })
    const query = ref.slug
      ? `slug=${encodeURIComponent(ref.slug)}`
      : `id=${encodeURIComponent(ref.id)}`
    fetch(`/api/content.php?action=news-article&${query}`, { credentials: 'same-origin' })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result?.article || typeof result.article !== 'object') {
          throw new Error(result?.error || 'Berita tidak dapat dimuat.')
        }
        setNewsArticle({ status: 'loaded', article: result.article, ref, error: '' })
      })
      .catch((error) => {
        setNewsArticle({ status: 'error', article: null, ref, error: error.message || 'Berita tidak dapat dimuat.' })
      })
  }

  const openKbArticle = (article) => {
    setKbArticleModal({ status: 'loading', article, error: '' })
    const query = article.slug
      ? `slug=${encodeURIComponent(article.slug)}`
      : `id=${encodeURIComponent(article.id)}`
    fetch(`/api/content.php?action=kb-article&${query}`, { credentials: 'same-origin' })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !result?.article || typeof result.article !== 'object') {
          throw new Error(result?.error || 'Artikel tidak dapat dimuat.')
        }
        setKbArticleModal({ status: 'loaded', article: result.article, error: '' })
      })
      .catch((error) => {
        setKbArticleModal({ status: 'error', article, error: error.message || 'Artikel tidak dapat dimuat.' })
      })
  }

  const { unreadTicketIds, markTicketRead } = notifications
  const activeTicketUnread = activePage === 'support' && Boolean(activeTicketId) && unreadTicketIds.has(String(activeTicketId))

  useEffect(() => {
    if (activeTicketUnread) markTicketRead(activeTicketId)
    // markTicketRead is recreated every render; only the unread state should trigger this.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [activeTicketUnread, activeTicketId])
  const supportUnread = unreadTicketIds.size
  const unpaidInvoiceCount = invoiceRecords.filter((invoice) => invoice.status === 'unpaid').length
  const nextUnpaidDueAt = invoiceRecords
    .filter((invoice) => invoice.status === 'unpaid' && invoice.due_at)
    .map((invoice) => invoice.due_at)
    .sort()[0] || null
  const activeServiceOrders = serviceOrders
    .filter(isServiceOrderActive)
    .sort((a, b) => {
      const aExp = a.expires_at ? new Date(String(a.expires_at).replace(' ', 'T')).getTime() : Number.MAX_SAFE_INTEGER
      const bExp = b.expires_at ? new Date(String(b.expires_at).replace(' ', 'T')).getTime() : Number.MAX_SAFE_INTEGER
      return aExp - bExp
    })
  const storageUsage = (() => {
    let usedBytes = 0
    let quotaBytes = 0
    let hasUsed = false
    let hasQuota = false
    for (const order of activeServiceOrders) {
      const storage = order?.storage
      if (!storage || typeof storage !== 'object') continue
      const used = Number(storage.used_bytes)
      const quota = Number(storage.quota_bytes)
      if (Number.isFinite(used) && used >= 0) {
        usedBytes += used
        hasUsed = true
      }
      if (Number.isFinite(quota) && quota > 0) {
        quotaBytes += quota
        hasQuota = true
      }
    }
    return {
      usedBytes,
      quotaBytes,
      hasUsed,
      hasQuota,
      pct: hasQuota ? Math.min(100, (usedBytes / quotaBytes) * 100) : 0,
    }
  })()
  // Menu Storage tampil selama client masih punya akses FileBrowser:
  // order storage aktif MAUPUN order yang expired tapi masih dalam grace
  // period (anchor = expires_at, fallback canceled_at/created_at — sama
  // seperti writeFilebrowserStorageSpec; default 720 jam).
  const hasActiveStoragePackage = serviceOrders.some((order) => {
    const storage = order?.storage
    if (!storage || typeof storage !== 'object') return false
    if (isServiceOrderActive(order)) return true
    const parseTs = (value) => {
      if (!value) return null
      const ts = new Date(String(value).replace(' ', 'T')).getTime()
      return Number.isFinite(ts) ? ts : null
    }
    const anchor = parseTs(order.expires_at) ?? parseTs(order.canceled_at) ?? parseTs(order.created_at)
    if (anchor === null) return false
    const graceHours = Number(storage.grace_hours)
    const graceMs = (Number.isFinite(graceHours) && graceHours > 0 ? graceHours : 720) * 3600 * 1000
    return anchor + graceMs > Date.now()
  })
  const kbArticleHtml = useMemo(() => {
    const content = kbArticleModal.article?.content
    if (typeof content !== 'string' || content.trim() === '') return ''
    try {
      return DOMPurify.sanitize(marked.parse(content, { async: false, breaks: true }))
    } catch {
      return ''
    }
  }, [kbArticleModal.article?.content])

  const customerName = profile?.name
    || [profile?.first_name, profile?.last_name].filter(Boolean).join(' ')
    || client.name
    || [client.first_name, client.last_name].filter(Boolean).join(' ')
    || (profile?.email || client.email)?.split('@')[0]
    || 'Pelanggan'
  const customerInitials = customerName
    .split(/\s+/)
    .slice(0, 2)
    .map((part) => part[0])
    .join('')
    .toUpperCase()
  const accountEmail = profile?.email || client.email || ''
  const accountCurrency = String(profile?.currency || wallet.currency || 'IDR').toUpperCase()
  const accountCurrencyLabel = accountCurrency === 'IDR' ? 'IDR · Rupiah' : accountCurrency

  const searchResults = useMemo(() => {
    const query = searchQuery.trim().toLowerCase()
    if (!query) return { services: [], invoices: [] }
    const matches = (...fields) => fields.some((field) => String(field ?? '').toLowerCase().includes(query))
    return {
      services: serviceOrders
        .filter((order) => matches(order.title, order.id, order.status))
        .slice(0, 5),
      invoices: invoiceRecords
        .filter((invoice) => matches(invoice.number, invoice.title, invoice.id, invoice.status))
        .slice(0, 5),
    }
  }, [searchQuery, serviceOrders, invoiceRecords])

  const searchLoading = serviceState === 'idle' || serviceState === 'loading'
    || invoiceState === 'idle' || invoiceState === 'loading'

  useEffect(() => {
    const onKeyDown = (event) => {
      if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault()
        searchInputRef.current?.focus()
        searchInputRef.current?.select()
      }
    }
    window.addEventListener('keydown', onKeyDown)
    return () => window.removeEventListener('keydown', onKeyDown)
  }, [])

  // Peta produk yang masih aktif per product_id — dipakai untuk memberi tahu
  // bahwa pembelian ulang akan memperpanjang masa aktif, bukan produk baru.
  const activeProductExpiry = (() => {
    const map = {}
    const now = Date.now()
    for (const order of serviceOrders) {
      if (order.status !== 'active' || !order.product_id || !order.expires_at) continue
      const expiry = new Date(String(order.expires_at).replace(' ', 'T')).getTime()
      if (!Number.isFinite(expiry) || expiry <= now) continue
      const key = String(order.product_id)
      if (map[key] === undefined || expiry > map[key]) map[key] = expiry
    }
    return map
  })()

  // Peta order storage aktif per source_slug — produk berbeda dalam kategori
  // yang sama tidak bisa dibeli sebagai order baru (diarahkan ke Ubah Paket).
  const activeStorageBySource = (() => {
    const map = {}
    const now = Date.now()
    for (const order of serviceOrders) {
      const source = order.storage?.source_slug
      if (order.status !== 'active' || !source) continue
      const expiry = order.expires_at ? new Date(String(order.expires_at).replace(' ', 'T')).getTime() : Infinity
      if (expiry <= now) continue
      const quota = Number(order.storage?.quota_bytes || 0)
      const existing = map[source]
      if (!existing || quota > Number(existing.storage?.quota_bytes || 0)) map[source] = order
    }
    return map
  })()

  const handleLogout = async () => {
    setIsLoggingOut(true)
    setNotice('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=logout', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'X-CSRF-Token': csrfToken,
        },
      })
      const result = await response.json()
      if (!response.ok || result.result !== true || result.error !== null) {
        throw new Error(result.error || 'Tidak dapat mengakhiri sesi. Coba lagi.')
      }
      window.location.replace('/login')
    } catch (error) {
      setNotice(error.message || 'Tidak dapat mengakhiri sesi. Coba lagi.')
      setIsLoggingOut(false)
      setAccountMenuOpen(false)
    }
  }

  const handleTicketCreate = async (event) => {
    event.preventDefault()
    const formData = new FormData(event.currentTarget)
    setIsCreatingTicket(true)
    setNotice('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=ticket-create', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify({
          support_helpdesk_id: String(formData.get('support_helpdesk_id') || ''),
          subject: String(formData.get('subject') || ''),
          content: String(formData.get('message') || ''),
          ...(ticketRelOrder ? { rel_type: 'order', rel_id: String(ticketRelOrder.id) } : {}),
        }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok || !result || !Number.isInteger(result.result)) {
        throw new Error(result?.error || 'Tiket tidak dapat dibuat.')
      }
      setTicket(null)
      setReplyOpen(false)
      setReplyText('')
      setTicketRelOrder(null)
      setTicketModalOpen(false)
      openPage('support')
      setActiveTicketId(result.result)
      setNotice('Tiket berhasil dibuat.')
    } catch (error) {
      setNotice(error.message || 'Tiket tidak dapat dibuat.')
    } finally {
      setIsCreatingTicket(false)
    }
  }

  const openReply = (quote = '') => {
    setReplyOpen(true)
    setReplyText((current) => {
      const quoted = quote ? `${quote.split('\n').map((line) => `> ${line}`).join('\n')}\n\n` : ''
      return current && quoted ? `${current.replace(/\s*$/, '')}\n\n${quoted}` : current || quoted
    })
    setTimeout(() => document.getElementById('ticket-reply-text')?.focus(), 0)
  }

  const handleTicketReply = async (event) => {
    event.preventDefault()
    setIsReplying(true)
    setNotice('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=ticket-reply', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify({ id: String(activeTicketId), content: replyText }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok || result?.result !== true) {
        throw new Error(result?.error || 'Balasan tidak dapat dikirim.')
      }
      const ticketResponse = await fetch(`/api/fossbilling-auth.php?action=ticket&id=${encodeURIComponent(activeTicketId)}`, {
        credentials: 'same-origin',
      })
      const ticketResult = await ticketResponse.json().catch(() => null)
      if (ticketResponse.ok && ticketResult?.ticket) setTicket(ticketResult.ticket)
      setReplyText('')
      setReplyOpen(false)
      setNotice('Balasan terkirim.')
    } catch (error) {
      setNotice(error.message || 'Balasan tidak dapat dikirim.')
    } finally {
      setIsReplying(false)
    }
  }

  // Muat URL FileBrowser (JWT fresh) setiap kali menu Storage dibuka.
  // JWT hanya dipakai untuk login awal — session cookie FileBrowser
  // (SameSite=None) bertahan ~24 jam di dalam iframe.
  useEffect(() => {
    if (authState !== 'authenticated' || activePage !== 'storage' || !hasActiveStoragePackage) return undefined
    let cancelled = false
    setStoragePage({ status: 'loading', url: '', error: '' })
    fetch('/api/fossbilling-auth.php?action=storage-url', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
      body: '{}',
    })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || typeof result?.url !== 'string') {
          throw new Error(result?.error || 'Storage Area tidak dapat dibuka.')
        }
        if (!cancelled) setStoragePage({ status: 'loaded', url: result.url, error: '' })
      })
      .catch((error) => {
        if (!cancelled) setStoragePage({ status: 'error', url: '', error: error.message || 'Storage Area tidak dapat dibuka.' })
      })
    return () => { cancelled = true }
  }, [authState, activePage, hasActiveStoragePackage, csrfToken, storagePageRetry])

  // --- Ubah paket storage (upgrade prorata / downgrade terjadwal) ---
  const openStoragePlan = (service, notice = '') => {
    setStoragePlanOrder(service)
    setStoragePlanNotice(notice)
    setStorageOptions({ status: 'loading', orders: [], error: '' })
  }

  const closeStoragePlan = () => {
    if (storagePlanBusy) return
    setStoragePlanOrder(null)
    setStoragePlanNotice('')
  }

  // Buka popup Ubah Paket dari order_id (mis. hasil konflik cart-add) —
  // data detail tetap diambil storage-options, jadi objek minimal cukup.
  const openStoragePlanByOrderId = (orderId, title, notice = '') => {
    if (!orderId) return false
    const service = serviceOrders.find((order) => String(order.id) === String(orderId))
      || { id: String(orderId), title: title || 'Paket storage' }
    openStoragePlan(service, notice)
    return true
  }

  const storagePlanOrderRow = storageOptions.orders.find(
    (row) => String(row.order_id) === String(storagePlanOrder?.id)
  )

  const refreshStorageOptions = async () => {
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=storage-options', { credentials: 'same-origin' })
      const result = await response.json().catch(() => null)
      if (!response.ok || !Array.isArray(result?.orders)) {
        throw new Error(result?.error || 'Opsi paket tidak dapat dimuat.')
      }
      setStorageOptions({ status: 'loaded', orders: result.orders, error: '' })
    } catch (error) {
      setStorageOptions({ status: 'error', orders: [], error: error.message || 'Opsi paket tidak dapat dimuat.' })
    }
  }

  useEffect(() => {
    if (!storagePlanOrder) return undefined
    const controller = new AbortController()
    fetch('/api/fossbilling-auth.php?action=storage-options', { credentials: 'same-origin', signal: controller.signal })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok || !Array.isArray(result?.orders)) {
          throw new Error(result?.error || 'Opsi paket tidak dapat dimuat.')
        }
        setStorageOptions({ status: 'loaded', orders: result.orders, error: '' })
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setStorageOptions({ status: 'error', orders: [], error: error.message || 'Opsi paket tidak dapat dimuat.' })
        }
      })
    return () => controller.abort()
  }, [storagePlanOrder])

  const postStorageChange = async (action, orderId, targetProductId, extra = {}) => {
    const response = await fetch(`/api/fossbilling-auth.php?action=${action}`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
      body: JSON.stringify({ order_id: String(orderId), target_product_id: String(targetProductId), ...extra }),
    })
    const result = await response.json().catch(() => null)
    if (!response.ok) {
      const err = new Error(result?.error || 'Perubahan paket tidak dapat diproses.')
      err.payload = result
      throw err
    }
    return result
  }

  // Tukar paket (upgrade/downgrade): tagih harga penuh paket tujuan,
  // langsung buka popup bayar tagihan. Bonus durasi dihitung backend.
  const handleStorageChange = async (option) => {
    if (!storagePlanOrderRow || !option?.direction) return
    setStoragePlanBusy(true)
    setStoragePlanNotice('')
    try {
      const result = await postStorageChange(`storage-${option.direction}`, storagePlanOrderRow.order_id, option.product_id)
      if (result.applied) {
        setStoragePlanNotice('Paket berhasil diubah.')
        await refreshStorageOptions()
        setServiceLoadAttempt((attempt) => attempt + 1)
      } else if (result.invoice_id) {
        await openInvoicePayById(result.invoice_id)
      }
    } catch (error) {
      if (error.payload?.invoice_id) {
        setStoragePlanNotice(`Masih ada tagihan perubahan paket belum dibayar (ID ${error.payload.invoice_id}).`)
      } else {
        setStoragePlanNotice(error.message || 'Perubahan paket tidak dapat diproses.')
      }
      await refreshStorageOptions().catch(() => {})
    } finally {
      setStoragePlanBusy(false)
    }
  }

  // --- Perpanjangan layanan (1/3/6/12 bulan) ---
  const openRenew = (service) => {
    setRenewTarget(service)
    setRenewMonths(null)
    setRenewNotice('')
    setRenewData({ status: 'loading', data: null, error: '' })
  }

  const closeRenew = () => {
    if (renewBusy) return
    setRenewTarget(null)
    setRenewNotice('')
  }

  useEffect(() => {
    if (!renewTarget) return undefined
    const controller = new AbortController()
    fetch(`/api/fossbilling-auth.php?action=renew-options&order_id=${encodeURIComponent(renewTarget.id)}`, { credentials: 'same-origin', signal: controller.signal })
      .then(async (response) => {
        const result = await response.json().catch(() => null)
        if (!response.ok) {
          throw new Error(result?.error || 'Opsi perpanjangan tidak dapat dimuat.')
        }
        setRenewData({ status: 'loaded', data: result, error: '' })
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setRenewData({ status: 'error', data: null, error: error.message || 'Opsi perpanjangan tidak dapat dimuat.' })
        }
      })
    return () => controller.abort()
  }, [renewTarget])

  const handleRenewPay = async () => {
    if (!renewTarget || !renewMonths) return
    setRenewBusy(true)
    setRenewNotice('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=renew-pay', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ order_id: String(renewTarget.id), months: renewMonths }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok) {
        const err = new Error(result?.error || 'Perpanjangan tidak dapat diproses.')
        err.payload = result
        throw err
      }
      if (result.invoice_id) {
        await openInvoicePayById(result.invoice_id)
      }
    } catch (error) {
      setRenewNotice(error.payload?.invoice_id
        ? `Masih ada tagihan perpanjangan belum dibayar (ID ${error.payload.invoice_id}).`
        : (error.message || 'Perpanjangan tidak dapat diproses.'))
      setRenewData((prev) => ({ ...prev, status: 'loading', data: null, error: '' }))
      fetch(`/api/fossbilling-auth.php?action=renew-options&order_id=${encodeURIComponent(renewTarget.id)}`, { credentials: 'same-origin' })
        .then(async (response) => {
          const result = await response.json().catch(() => null)
          if (!response.ok) throw new Error(result?.error || 'Opsi perpanjangan tidak dapat dimuat.')
          setRenewData({ status: 'loaded', data: result, error: '' })
        })
        .catch((reloadError) => setRenewData({ status: 'error', data: null, error: reloadError.message }))
    } finally {
      setRenewBusy(false)
    }
  }

  const handleRenewCancel = async () => {
    if (!renewTarget || !renewData.data?.pending?.invoice_id) return
    const confirmed = window.confirm('Batalkan tagihan perpanjangan yang belum dibayar?')
    if (!confirmed) return
    setRenewBusy(true)
    setRenewNotice('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=storage-change-cancel', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ order_id: String(renewTarget.id), kind: 'renewal' }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok || result?.result !== true) {
        throw new Error(result?.error || 'Pembatalan tidak dapat diproses.')
      }
      setRenewNotice('Tagihan perpanjangan dibatalkan.')
      setRenewData({ status: 'loading', data: null, error: '' })
      const reload = await fetch(`/api/fossbilling-auth.php?action=renew-options&order_id=${encodeURIComponent(renewTarget.id)}`, { credentials: 'same-origin' })
      const reloadResult = await reload.json().catch(() => null)
      if (reload.ok) {
        setRenewData({ status: 'loaded', data: reloadResult, error: '' })
      }
    } catch (error) {
      setRenewNotice(error.message || 'Pembatalan tidak dapat diproses.')
    } finally {
      setRenewBusy(false)
    }
  }

  const handleStorageChangeCancel = async (kind) => {
    if (!storagePlanOrderRow) return
    const confirmed = window.confirm(kind === 'upgrade'
      ? 'Batalkan tagihan perubahan paket yang belum dibayar?'
      : 'Batalkan downgrade terjadwal? Paket kembali ke kondisi semula.')
    if (!confirmed) return
    setStoragePlanBusy(true)
    setStoragePlanNotice('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=storage-change-cancel', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ order_id: String(storagePlanOrderRow.order_id), kind }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok || result?.result !== true) {
        throw new Error(result?.error || 'Pembatalan tidak dapat diproses.')
      }
      setStoragePlanNotice('Perubahan paket dibatalkan.')
      await refreshStorageOptions()
      setServiceLoadAttempt((attempt) => attempt + 1)
    } catch (error) {
      setStoragePlanNotice(error.message || 'Pembatalan tidak dapat diproses.')
    } finally {
      setStoragePlanBusy(false)
    }
  }

  const handleTicketClose = async () => {
    if (!window.confirm('Tutup tiket ini? Tiket yang sudah ditutup tidak dapat dibuka kembali.')) return
    setIsClosingTicket(true)
    setNotice('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=ticket-close', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify({ id: String(activeTicketId) }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok || result?.result !== true) {
        throw new Error(result?.error || 'Tiket tidak dapat ditutup.')
      }
      const ticketResponse = await fetch(`/api/fossbilling-auth.php?action=ticket&id=${encodeURIComponent(activeTicketId)}`, {
        credentials: 'same-origin',
      })
      const ticketResult = await ticketResponse.json().catch(() => null)
      if (ticketResponse.ok && ticketResult?.ticket) setTicket(ticketResult.ticket)
      setReplyOpen(false)
      setReplyText('')
      setNotice('Tiket berhasil ditutup.')
    } catch (error) {
      setNotice(error.message || 'Tiket tidak dapat ditutup.')
    } finally {
      setIsClosingTicket(false)
    }
  }

  const handleProfileUpdate = async (event) => {
    event.preventDefault()
    setIsSavingProfile(true)
    setNotice('')
    try {
      const formData = new FormData(event.currentTarget)
      const payload = Object.fromEntries(formData.entries())
      payload.phone_cc = typeof profile?.phone_cc === 'string' ? profile.phone_cc : ''
      const response = await fetch('/api/fossbilling-auth.php?action=profile-update', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify(payload),
      })
      const result = await response.json()
      if (!response.ok || !result.profile || typeof result.profile !== 'object') {
        throw new Error(result.error || 'Profil tidak dapat diperbarui.')
      }
      setProfile(result.profile)
      setClient((current) => ({ ...current, ...result.profile }))
      setNotice('Profil berhasil diperbarui.')
    } catch (error) {
      setNotice(error.message || 'Profil tidak dapat diperbarui.')
    } finally {
      setIsSavingProfile(false)
    }
  }

  const handlePasswordUpdate = async (event) => {
    event.preventDefault()
    const form = event.currentTarget
    const formData = new FormData(form)
    const currentPassword = formData.get('current_password')
    const newPassword = formData.get('new_password')
    const confirmPassword = formData.get('confirm_password')

    if (
      typeof currentPassword !== 'string'
      || typeof newPassword !== 'string'
      || typeof confirmPassword !== 'string'
    ) {
      setNotice('Data password tidak valid.')
      return
    }
    if (newPassword.length < 8) {
      setNotice('Password baru harus terdiri dari minimal 8 karakter.')
      return
    }
    if (!/[A-Z]/.test(newPassword) || !/[a-z]/.test(newPassword) || !/[^A-Za-z0-9]/.test(newPassword)) {
      setNotice('Password baru harus memiliki minimal 1 huruf uppercase, 1 huruf lowercase, dan 1 simbol.')
      return
    }
    if (newPassword !== confirmPassword) {
      setNotice('Konfirmasi password baru belum sama.')
      return
    }

    setIsChangingPassword(true)
    setNotice('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=password-change', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify({
          current_password: currentPassword,
          new_password: newPassword,
          confirm_password: confirmPassword,
        }),
      })
      const result = await response.json().catch(() => null)
      if (!result || typeof result !== 'object') {
        throw new Error('Respons server tidak valid. Periksa konfigurasi endpoint API.')
      }
      if (!response.ok || result.result !== true || result.error !== null) {
        throw new Error(
          typeof result.error === 'string' && result.error
            ? result.error
            : 'Password tidak dapat diperbarui. Silakan coba lagi.',
        )
      }
      form.reset()
      setNotice('Password berhasil diperbarui.')
    } catch (error) {
      setNotice(error.message || 'Password tidak dapat diperbarui. Silakan coba lagi.')
    } finally {
      setIsChangingPassword(false)
    }
  }

  const orderCategory = orderCategories.some((item) => item.id === selectedOrderCategory) ? selectedOrderCategory : orderCategories[0]?.id ?? null
  const selectOrderCategory = (id) => {
    const from = orderCategories.findIndex((item) => item.id === orderCategory)
    const to = orderCategories.findIndex((item) => item.id === id)
    setOrderSlide(to < from ? 'prev' : 'next')
    setSelectedProductId(null)
    setSelectedPeriod(null)
    setSelectedOrderCategory(id)
  }

  const loadPaymentStatus = async (paymentId) => {
    setPaymentStatus((current) => ({ ...current, state: 'loading', error: '' }))
    setStatusCooldown(true)
    window.setTimeout(() => setStatusCooldown(false), 3000)
    try {
      const response = await fetch(`/api/fossbilling-auth.php?action=payment-status&payment_id=${encodeURIComponent(paymentId)}`, { credentials: 'same-origin' })
      const result = await response.json().catch(() => null)
      if (!response.ok || !result?.payment) throw new Error(result?.error || 'Status pembayaran tidak dapat dimuat.')
      setPaymentStatus({ state: 'ready', data: result.payment, error: '' })
    } catch (error) {
      setPaymentStatus({ state: 'error', data: null, error: error.message || 'Status pembayaran tidak dapat dimuat.' })
    }
  }

  const handleCancelPayment = async () => {
    const reason = cancelReason === 'Alasan lainnya' ? cancelOther.trim() : cancelReason
    if (!reason) {
      setCancelError(cancelReason === 'Alasan lainnya' ? 'Tuliskan alasan pembatalan.' : 'Pilih alasan pembatalan.')
      return
    }
    setIsCancelling(true)
    setCancelError('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=payment-cancel', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ payment_id: paymentResult.payment.payment_id, reason }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok) throw new Error(result?.error || 'Pesanan tidak dapat dibatalkan.')
      setCancelOpen(false)
      setCancelReason('')
      setCancelOther('')
      setNotice(result?.invoice_cancelled === false ? 'Pembayaran dibatalkan, tetapi invoice belum dapat dibatalkan otomatis. Hubungi admin.' : 'Pesanan dan invoice berhasil dibatalkan.')
      loadPaymentStatus(paymentResult.payment.payment_id)
    } catch (error) {
      setCancelError(error.message || 'Pesanan tidak dapat dibatalkan.')
    } finally {
      setIsCancelling(false)
    }
  }

  const paymentId = paymentResult?.payment?.payment_id || null
  const paymentType = paymentResult?.payment?.payment_type || ''
  const PAYMENT_TERMINAL = new Set(['PAID', 'EXPIRED', 'CANCELED', 'CANCELLED', 'FAILED'])
  const paymentPending = Boolean(paymentId) && activePage === 'payment'
    && (!paymentStatus.data || !PAYMENT_TERMINAL.has(String(paymentStatus.data.status || '').toUpperCase()))
  const paymentPollMs = ['qris', 'gopay'].includes(paymentType) ? 5000 : 15000
  useEffect(() => {
    if (!paymentPending || !paymentId) return undefined
    const timer = window.setInterval(() => loadPaymentStatus(paymentId), paymentPollMs)
    return () => window.clearInterval(timer)
  }, [paymentPending, paymentId, paymentPollMs])

  const paidNoticeRef = useRef('')
  useEffect(() => {
    const pid = paymentResult?.payment?.payment_id
    if (!pid) { paidNoticeRef.current = ''; return }
    if (paymentStatus.data?.status !== 'PAID' || paidNoticeRef.current === pid) return
    paidNoticeRef.current = pid
    const amount = paymentStatus.data?.merchant_receives ?? paymentResult?.invoice?.total ?? paymentStatus.data?.amount
    setNotice(paymentResult?.wallet_topup === true
      ? `Pembayaran berhasil. Saldo ditambahkan sebesar ${formatFullPrice(amount, 'IDR')}.`
      : `Pembayaran berhasil. Tagihan ${paymentStatus.data?.order_id || paymentResult?.invoice?.id || ''} telah lunas — layanan dan tagihan diperbarui.`)
    setWalletLoadAttempt((attempt) => attempt + 1)
    setInvoiceLoadAttempt((attempt) => attempt + 1)
    setServiceLoadAttempt((attempt) => attempt + 1)
  }, [paymentStatus.data, paymentResult])

  const handleCheckout = async () => {
    setCheckoutError('')
    if (cart.items.length === 0) {
      setCheckoutError('Keranjang masih kosong.')
      return
    }
    if (!paymentMethod) {
      setCheckoutError('Pilih metode pembayaran terlebih dahulu.')
      return
    }
    if (paymentMethod === 'va:' || (!paymentMethod.startsWith('va:') && !paymentMethod.startsWith('qris:') && paymentMethod !== 'gopay:')) {
      setCheckoutError('Metode ini belum tersedia. Pilih bank Virtual Account atau QRIS.')
      return
    }

    setIsPaying(true)
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=checkout', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ method: paymentMethod }),
      })
      const result = await response.json().catch(() => null)
      if (result?.paid_with_credits === true) {
        setCart((current) => ({ ...current, items: [], total: 0 }))
        setPaymentMethod('')
        setNotice(`Pesanan berhasil dibayar dengan saldo${result?.invoice?.total ? ` sebesar ${formatFullPrice(result.invoice.total, cart.currency)}` : ''}.`)
        setWalletLoadAttempt((attempt) => attempt + 1)
        setInvoiceLoadAttempt((attempt) => attempt + 1)
        setServiceLoadAttempt((attempt) => attempt + 1)
        openPage('services')
        return
      }
      if (!response.ok || typeof result?.payment?.payment_id !== 'string') {
        const change = result?.storage_change
        if (change?.order_id) {
          openStoragePlanByOrderId(change.order_id, change.order_title, result?.error || '')
        }
        throw new Error(result?.error || 'Checkout gagal diproses.')
      }
      setPaymentResult(result)
      setPaymentStatus({ state: 'idle', data: null, error: '' })
      setCart((current) => ({ ...current, items: [], total: 0 }))
      setPaymentMethod('')
      openPage('payment')
      loadPaymentStatus(result.payment.payment_id)
    } catch (error) {
      setCheckoutError(error.message || 'Checkout gagal diproses.')
    } finally {
      setIsPaying(false)
    }
  }

  const handleCheckoutBalance = async () => {
    if (!checkoutBalancePassword) {
      setCheckoutBalanceError('Masukkan password akun untuk konfirmasi.')
      return
    }
    setIsCheckoutBalanceBusy(true)
    setCheckoutBalanceError('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=checkout-balance', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ password: checkoutBalancePassword }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok || result?.result !== true) {
        const change = result?.storage_change
        if (change?.order_id) {
          openStoragePlanByOrderId(change.order_id, change.order_title, result?.error || '')
        }
        throw new Error(result?.error || 'Checkout dengan saldo gagal diproses.')
      }
      setCheckoutBalanceOpen(false)
      setCheckoutBalancePassword('')
      setCart((current) => ({ ...current, items: [], total: 0 }))
      setNotice(`Pesanan berhasil dibayar dengan saldo${result?.invoice?.total ? ` sebesar ${formatFullPrice(result.invoice.total, cart.currency)}` : ''}.`)
      setWalletLoadAttempt((attempt) => attempt + 1)
      setInvoiceLoadAttempt((attempt) => attempt + 1)
      setServiceLoadAttempt((attempt) => attempt + 1)
      openPage('services')
    } catch (error) {
      setCheckoutBalanceError(error.message || 'Checkout dengan saldo gagal diproses.')
    } finally {
      setIsCheckoutBalanceBusy(false)
    }
  }

  const handleTopup = async () => {
    const amount = Number(String(topupAmount).replace(/[^0-9]/g, ''))
    if (!Number.isInteger(amount) || amount < 10000 || amount > 100000000) {
      setTopupError('Nominal penambahan saldo harus antara Rp 10.000 dan Rp 100.000.000.')
      return
    }
    if (!topupMethod) {
      setTopupError('Pilih metode pembayaran terlebih dahulu.')
      return
    }
    setIsTopupBusy(true)
    setTopupError('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=wallet-topup', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ amount, method: topupMethod }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok || typeof result?.payment?.payment_id !== 'string') {
        throw new Error(result?.error || 'Pembayaran gagal diproses.')
      }
      setPaymentResult(result)
      setPaymentStatus({ state: 'idle', data: null, error: '' })
      setTopupOpen(false)
      setTopupAmount('')
      setTopupMethod('')
      openPage('payment')
      loadPaymentStatus(result.payment.payment_id)
    } catch (error) {
      setTopupError(error.message || 'Pembayaran gagal diproses.')
    } finally {
      setIsTopupBusy(false)
    }
  }

  const handlePayWithBalance = async () => {
    if (!invoicePayModal || !balancePayOpen) return
    setIsBalancePayBusy(true)
    setBalancePayError('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=pay-invoice-balance', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ invoice_id: String(invoicePayModal.id) }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok || result?.result !== true) {
        throw new Error(result?.error || 'Pembayaran dengan saldo gagal diproses.')
      }
      setInvoicePayModal(null)
      setBalancePayOpen(false)
      setInvoicePayMethod('')
      setInvoicePayError('')
      setBalancePayError('')
      setNotice(`Tagihan ${invoicePayModal.number || `#${invoicePayModal.id}`} berhasil dibayar dengan saldo.`)
      setWalletLoadAttempt((attempt) => attempt + 1)
      setInvoiceLoadAttempt((attempt) => attempt + 1)
      setServiceLoadAttempt((attempt) => attempt + 1)
    } catch (error) {
      setBalancePayError(error.message || 'Pembayaran dengan saldo gagal diproses.')
    } finally {
      setIsBalancePayBusy(false)
    }
  }

  const handleOpenInvoicePay = async (invoice) => {
    if (isCheckingInvoicePayment) return
    setIsCheckingInvoicePayment(true)
    try {
      const response = await fetch(`/api/fossbilling-auth.php?action=invoice-payment&id=${encodeURIComponent(invoice.id)}`, { credentials: 'same-origin' })
      const result = await response.json().catch(() => null)
      if (response.ok && result?.payment?.payment_id) {
        setPaymentResult(result)
        setPaymentStatus({ state: 'idle', data: null, error: '' })
        setNotice('Melanjutkan pembayaran yang masih berlaku.')
        openPage('payment')
        loadPaymentStatus(result.payment.payment_id)
        return
      }
    } catch {
      // Gagal cek — lanjutkan ke pemilihan metode seperti biasa.
    } finally {
      setIsCheckingInvoicePayment(false)
    }
    setInvoicePayModal(invoice)
    setInvoicePayMethod('')
    setInvoicePayError('')
  }

  // Buka popup bayar tagihan langsung dari popup ubah paket storage.
  const openInvoicePayById = async (invoiceId) => {
    if (!invoiceId || isCheckingInvoicePayment) return
    setStoragePlanNotice('')
    try {
      const response = await fetch(`/api/fossbilling-auth.php?action=invoice&id=${encodeURIComponent(invoiceId)}`, { credentials: 'same-origin' })
      const result = await response.json().catch(() => null)
      if (!response.ok || !result?.invoice) {
        throw new Error(result?.error || 'Tagihan tidak dapat dimuat.')
      }
      setStoragePlanOrder(null)
      setRenewTarget(null)
      setRenewNotice('')
      await handleOpenInvoicePay(result.invoice)
    } catch (error) {
      setStoragePlanNotice(error.message || 'Tagihan tidak dapat dimuat.')
      setRenewNotice(error.message || 'Tagihan tidak dapat dimuat.')
    }
  }

  const handlePayInvoice = async () => {
    if (!invoicePayModal) return
    if (!invoicePayMethod) {
      setInvoicePayError('Pilih metode pembayaran terlebih dahulu.')
      return
    }
    setIsPayingInvoice(true)
    setInvoicePayError('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=pay-invoice', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ invoice_id: String(invoicePayModal.id), method: invoicePayMethod }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok || typeof result?.payment?.payment_id !== 'string') {
        throw new Error(result?.error || 'Pembayaran gagal diproses.')
      }
      setPaymentResult(result)
      setPaymentStatus({ state: 'idle', data: null, error: '' })
      setInvoicePayModal(null)
      setInvoicePayMethod('')
      if (result?.resumed === true) {
        setNotice('Melanjutkan pembayaran yang masih berlaku.')
      }
      openPage('payment')
      loadPaymentStatus(result.payment.payment_id)
    } catch (error) {
      setInvoicePayError(error.message || 'Pembayaran gagal diproses.')
    } finally {
      setIsPayingInvoice(false)
    }
  }

  const downloadInvoicePdf = async (id, number) => {
    if (isPdfDownloading) return
    setIsPdfDownloading(true)
    try {
      const response = await fetch(`/api/fossbilling-auth.php?action=invoice-pdf&id=${encodeURIComponent(id)}`, { credentials: 'same-origin' })
      if (!response.ok) {
        const result = await response.json().catch(() => null)
        throw new Error(result?.error || 'PDF tidak dapat diunduh.')
      }
      const blob = await response.blob()
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = `${number || `invoice-${id}`}.pdf`
      a.click()
      URL.revokeObjectURL(url)
    } catch (err) {
      setNotice(err.message || 'PDF tidak dapat diunduh.')
    } finally {
      setIsPdfDownloading(false)
    }
  }

  const renderMenuPage = () => {
    if (activePage === 'payment') {
      const created = paymentResult?.payment
      const status = paymentStatus.data
      const rows = status ? [
        ['Payment ID', status.payment_id], ['Order ID', status.order_id], ['Bank', status.bank_code],
        ['Nomor VA', status.va_number], ['Nominal', formatFullPrice(status.amount, status.currency || 'IDR')],
        ['Diterima merchant', status.merchant_receives != null ? formatFullPrice(status.merchant_receives, status.currency || 'IDR') : null],
        ['Tipe', status.payment_type], ['Status', status.status], ['Kedaluwarsa', status.expired_at],
        ['Dibuat', status.created_at], ['Dibayar', status.paid_at], ['Pengirim', status.sender_name],
      ].filter(([, value]) => value !== null && value !== undefined && value !== '') : []
      return (
        <section className="dashboard-page-panel">
          <div className="dashboard-page-heading">
            <div><span className="dashboard-section-kicker">PEMBAYARAN</span><h2>Status pembayaran</h2><p>Data respons dari {created?.payment_type === 'gopay' ? 'gateway QRIS' : 'Komerce'} untuk pembayaran {['qris', 'gopay'].includes(created?.payment_type) ? 'QRIS' : 'Virtual Account'}.</p></div>
          </div>
          {!created ? (
            <div className="dashboard-empty-state"><span><CreditCard size={22} /></span><strong>Belum ada pembayaran</strong><p>Mulai dari keranjang untuk membuat pembayaran.</p><button className="dashboard-outline-action" type="button" onClick={() => openPage('orders')}>Lihat produk</button></div>
          ) : (
            <div className="dashboard-payment-result">
              {['qris', 'gopay'].includes(created.payment_type) ? <QrisPanel payment={created} /> : (
              <div className="dashboard-payment-va">
                <div>
                  <small>Nomor Virtual Account {created.bank_name || created.bank_code}</small>
                  <strong>{created.va_number} <CopyVaButton value={created.va_number} /></strong>
                  <small>Nama Virtual Account</small>
                  <b>{VA_ACCOUNT_NAME}</b>
                  <small>Nominal yang harus dibayar</small>
                  <b>{formatFullPrice(created.amount, 'IDR')}</b>
                </div>
                {getPaymentGuide(created.bank_code)?.logo && <img src={getPaymentGuide(created.bank_code).logo} alt={created.bank_name || created.bank_code} referrerPolicy="no-referrer" />}
              </div>
              )}
              {paymentStatus.state === 'loading' && <p className="dashboard-powered-by">Memuat status pembayaran...</p>}
              {paymentStatus.state === 'error' && <p className="dashboard-checkout-error" role="alert">{paymentStatus.error}</p>}
              {rows.length > 0 && <dl className="dashboard-payment-data">{rows.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{String(value)}</dd></div>)}</dl>}
              <div className="dashboard-payment-actions">
              <button className="dashboard-outline-action" type="button" disabled={statusCooldown || paymentStatus.state === 'loading'} onClick={() => loadPaymentStatus(created.payment_id)}>Perbarui status</button>
              <button className="dashboard-danger-action" type="button" disabled={paymentStatus.data?.status !== 'PENDING'} onClick={() => { setCancelError(''); setCancelOpen(true) }}>Batalkan pesanan</button>
              {komercePaymentUrl(created.payment_url) && <a className="dashboard-outline-action" href={komercePaymentUrl(created.payment_url)} target="_blank" rel="noopener noreferrer">Buka halaman pembayaran (uji)</a>}
              </div>
              {!['qris', 'gopay'].includes(created.payment_type) && <PaymentGuide bankCode={created.bank_code} />}
            </div>
          )}
          {cancelOpen && (
            <div className="dashboard-modal-backdrop" role="presentation">
              <div className="dashboard-modal" role="dialog" aria-modal="true" aria-labelledby="cancel-title">
                <h3 id="cancel-title">Batalkan pesanan?</h3>
                <p>{created?.payment_type === 'qris' ? 'Kode QRIS tidak boleh dibayar lagi setelah pesanan dibatalkan.' : 'Virtual Account akan dinonaktifkan dan tidak dapat dipakai lagi.'}</p>
                <label>Alasan pembatalan
                  <select value={cancelReason} onChange={(event) => { setCancelReason(event.target.value); setCancelError('') }}>
                    <option value="">Pilih alasan</option>
                    <option>Salah memilih produk</option>
                    <option>Ingin mengganti metode pembayaran</option>
                    <option>Harga tidak sesuai</option>
                    <option>Tidak jadi membeli</option>
                    <option>Alasan lainnya</option>
                  </select>
                </label>
                {cancelReason === 'Alasan lainnya' && (
                  <label>Tulis alasan
                    <textarea rows={3} maxLength={200} value={cancelOther} onChange={(event) => { setCancelOther(event.target.value); setCancelError('') }} />
                  </label>
                )}
                {cancelError && <p className="dashboard-checkout-error" role="alert">{cancelError}</p>}
                <div className="dashboard-modal-actions">
                  <button className="dashboard-outline-action" type="button" disabled={isCancelling} onClick={() => setCancelOpen(false)}>Kembali</button>
                  <button className="dashboard-danger-action" type="button" disabled={isCancelling} onClick={handleCancelPayment}>{isCancelling ? 'Membatalkan...' : 'Ya, batalkan'}</button>
                </div>
              </div>
            </div>
          )}
        </section>
      )
    }

    if (activePage === 'checkout') {
      const customerLabel = [client.first_name, client.last_name].filter(Boolean).join(' ') || client.name || customerName
      return (
        <section className="dashboard-page-panel">
          <div className="dashboard-page-heading">
            <div><span className="dashboard-section-kicker">PEMBAYARAN</span><h2>Checkout</h2><p>Tinjau pesananmu, lalu pilih metode pembayaran.</p></div>
            <button className="dashboard-product-back" type="button" onClick={() => openPage('orders')}><ArrowLeft size={14} /> Tambah produk</button>
          </div>
          {cart.items.length === 0 ? (
            <div className="dashboard-empty-state"><span><ShoppingCart size={22} /></span><strong>Keranjang masih kosong</strong><p>Pilih produk di menu Order untuk memulai.</p><button className="dashboard-outline-action" type="button" onClick={() => openPage('orders')}>Lihat produk</button></div>
          ) : (
            <div className="dashboard-checkout-layout">
              <div className="dashboard-checkout-main">
                <h3 className="dashboard-checkout-title">Ringkasan pesanan</h3>
                <ul className="dashboard-checkout-items">
                  {groupCartItems(cart.items).map((item) => {
                    const categoryId = orderProducts.find((product) => String(product.id) === item.product_id)?.category_id
                    const categoryName = orderCategories.find((category) => category.id === categoryId)?.name
                    const itemName = categoryName ? `${item.title} - ${categoryName}` : item.title
                    return (
                      <li key={item.key}>
                        <span><strong>{itemName}{item.count > 1 && <em className="dashboard-count" aria-label={`${item.count} item`}>X {item.count}</em>}</strong><small>Langganan {(periodLabels[item.period] || item.period || '-').toLowerCase()}</small></span>
                        <strong>{formatFullPrice(item.total, cart.currency)}</strong>
                        <button type="button" aria-label={`Hapus satu ${item.title}`} disabled={isCartBusy} onClick={() => updateCart('cart-remove', { id: item.lastId })}><X size={14} /></button>
                      </li>
                    )
                  })}
                </ul>
                {cartError && <p className="dashboard-checkout-error" role="alert">{cartError}</p>}

                <h3 className="dashboard-checkout-title">Metode pembayaran</h3>
                {paymentMethods.status === 'loading' && <p className="dashboard-powered-by">Memuat metode pembayaran...</p>}
                {paymentMethods.status === 'error' && <p className="dashboard-checkout-error" role="alert">{paymentMethods.error}</p>}
                {(() => {
                  const methodId = (method) => `${method.payment_type}:${method.bank_code || ''}`
                  const vaMethods = paymentMethods.items.filter((method) => method.payment_type === 'va' && method.bank_code !== 'BJB' && method.bank_code !== 'SMBC' && method.bank_code !== 'DBS')
                  const otherMethods = paymentMethods.items.filter((method) => method.payment_type !== 'va' && method.payment_type !== 'qris')
                  return (
                    <>
                      {vaMethods.length > 0 && (
                        <>
                          <p className="dashboard-payment-group">Virtual Account</p>
                          <div className="dashboard-bank-grid" role="radiogroup" aria-label="Virtual Account">
                            {vaMethods.map((method) => (
                              <button type="button" role="radio" aria-checked={paymentMethod === methodId(method)} aria-label={`Virtual Account ${method.display_name}`} title={method.display_name} className={`dashboard-bank-option${paymentMethod === methodId(method) ? ' is-active' : ''}`} key={methodId(method)} onClick={() => { setPaymentMethod(methodId(method)); setCheckoutError('') }}>
                                {typeof method.logo_url === 'string' && method.logo_url.startsWith('https://')
                                  ? <img src={method.logo_url} alt="" loading="lazy" />
                                  : <span>{method.bank_code}</span>}
                              </button>
                            ))}
                            <button type="button" role="radio" aria-checked={paymentMethod === 'qris:'} aria-label="QRIS" title="QRIS" className={`dashboard-bank-option dashboard-bank-qris${paymentMethod === 'qris:' ? ' is-active' : ''}`} onClick={() => { setPaymentMethod('qris:'); setCheckoutError('') }}>
                              <img src={QRIS_LOGO_URL} alt="" loading="lazy" referrerPolicy="no-referrer" />
                              <span>QRIS</span>
                            </button>
                            <button type="button" className="dashboard-bank-option dashboard-bank-balance" aria-label="Bayar dengan saldo" title="Bayar dengan saldo" onClick={() => { setCheckoutBalancePassword(''); setCheckoutBalanceError(''); setCheckoutBalanceOpen(true) }}>
                              <Wallet size={22} />
                              <span>Saldo</span>
                            </button>
                          </div>
                          <p className="dashboard-fee-note">* Biaya transaksi virtual account Rp 4.440,-</p>
                          <p className="dashboard-fee-note">* QRIS dikenai biaya transaksi MDR 0,29% (+0,7% untuk nominal di atas Rp 100.000); nominal akhir mendapat kode unik.</p>
                        </>
                      )}
                      {otherMethods.length > 0 && (
                        <div className="dashboard-payment-options" role="radiogroup" aria-label="Metode lainnya">
                          {otherMethods.map((method) => (
                            <button type="button" role="radio" aria-checked={paymentMethod === methodId(method)} className={`dashboard-payment-option${paymentMethod === methodId(method) ? ' is-active' : ''}`} key={methodId(method)} onClick={() => { setPaymentMethod(methodId(method)); setCheckoutError('') }}>
                              <span className="dashboard-payment-radio" />
                              <span><strong>{method.display_name}</strong><small>Minimal Rp {Number(method.min_amount || 0).toLocaleString('id-ID')}</small></span>
                            </button>
                          ))}
                        </div>
                      )}
                    </>
                  )
                })()}
              </div>

              <aside className="dashboard-checkout-summary">
                <h3 className="dashboard-checkout-title">Total pembayaran</h3>
                <dl>
                  <div><dt>Pelanggan</dt><dd>{customerLabel}</dd></div>
                  <div><dt>Jumlah item</dt><dd>{cart.items.length}</dd></div>
                  <div><dt>Subtotal</dt><dd>{formatFullPrice(cart.total, cart.currency)}</dd></div>
                  {paymentMethod && <div><dt>Biaya transaksi</dt><dd>{formatFullPrice(transactionFee(paymentMethod, cart.total), cart.currency)}</dd></div>}
                </dl>
                {cart.items.some((item) => activeProductExpiry[String(item.product_id)]) && (
                  <p className="dashboard-product-renew-note">Beberapa produk di keranjang masih aktif di akunmu — setelah pembayaran berhasil, durasi produk yang sama akan bertambah, bukan membuat produk baru.</p>
                )}
                <div className="dashboard-checkout-total"><span>Total</span><strong>{formatFullPrice(Number(cart.total) + transactionFee(paymentMethod, cart.total), cart.currency)}</strong></div>
                <button className="dashboard-primary-action dashboard-checkout-button" type="button" disabled={cart.items.length === 0 || isCartBusy || isPaying} onClick={handleCheckout}>
                  <CreditCard size={16} /> Checkout
                </button>
                {checkoutError && <p className="dashboard-checkout-error" role="alert">{checkoutError}</p>}
              </aside>
            </div>
          )}
          {isPaying && <div className="dashboard-pay-overlay" role="status"><span className="dashboard-pay-spinner" /><strong>Membuat pembayaran...</strong><small>Mohon tunggu, jangan tutup halaman ini.</small></div>}
        </section>
      )
    }

    if (activePage === 'orders') {
      return (
        <section className="dashboard-page-panel">
          <div className="dashboard-page-heading">
            <div><span className="dashboard-section-kicker">PRODUK SANGATTA CLOUD</span><h2>Order</h2><p>Pilih produk yang sesuai dengan kebutuhanmu.</p></div>
          </div>
          {orderState === 'loading' ? (
            <div className="dashboard-profile-loading" role="status">Memuat daftar produk...</div>
          ) : orderState === 'error' ? (
            <div className="dashboard-profile-load-error" role="alert">
              <p>{orderError}</p>
              <button type="button" className="dashboard-profile-retry" onClick={() => setOrderLoadAttempt((attempt) => attempt + 1)}>Coba lagi</button>
            </div>
          ) : orderProducts.length > 0 ? (
            <>
            {orderCategories.length > 1 && (
              <div className="dashboard-filter-tabs" role="tablist" aria-label="Kategori produk">
                {orderCategories.map((item) => <button type="button" role="tab" aria-selected={orderCategory === item.id} className={orderCategory === item.id ? 'dashboard-filter-active' : ''} key={item.id} onClick={() => selectOrderCategory(item.id)}>{item.name}</button>)}
              </div>
            )}
            <div className={`dashboard-product-grid pager-${orderSlide}`} key={orderCategory}>
              {orderProducts.filter((product) => (orderCategory === null || product.category_id === orderCategory) && (selectedProductId === null || product.id === selectedProductId)).map((product) => {
                const isSelected = selectedProductId === product.id
                const periods = [
                  { id: product.monthly_period || '1M', label: 'Bulanan', price: product.monthly_price, unit: 'bulan' },
                  { id: product.annual_period || '1Y', label: 'Tahunan', price: product.annual_price, unit: 'tahun' },
                ]
                const productExpiry = activeProductExpiry[String(product.id)]
                const expiryLabel = productExpiry
                  ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric' }).format(new Date(productExpiry))
                  : null
                const head = (
                  <div className="dashboard-product-head">
                    <h3>{product.name}</h3>
                    {productExpiry && <span className="dashboard-product-active-badge">Aktif s.d. {expiryLabel}</span>}
                    {product.storage && <strong className="dashboard-product-storage">{product.storage}</strong>}
                  </div>
                )

                if (!isSelected) {
                  return (
                    <article className="dashboard-product-card is-selectable" key={product.id} role="button" tabIndex={0} onClick={() => { setSelectedProductId(product.id); setSelectedPeriod(null) }} onKeyDown={(event) => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); setSelectedProductId(product.id); setSelectedPeriod(null) } }}>
                      {head}
                      {product.description && <p>{product.description}</p>}
                      <div className="dashboard-product-prices">
                        {periods.map((period) => <span key={period.id}><small>{period.label}</small><strong>{orderCurrency} {formatCompactPrice(period.price)}<small> / {period.unit}</small></strong></span>)}
                      </div>
                    </article>
                  )
                }

                return (
                  <article className="dashboard-product-card is-expanded" key={product.id}>
                    <button className="dashboard-product-back" type="button" onClick={() => { setSelectedProductId(null); setSelectedPeriod(null) }}><ArrowLeft size={14} /> Pilih produk lain</button>
                    {head}
                    {product.description && <p>{product.description}</p>}
                    {productExpiry && (
                      <p className="dashboard-product-renew-note">
                        Produk ini masih aktif hingga <strong>{expiryLabel}</strong>. Pembelian ini akan menambah durasi masa aktif produk yang sama, bukan membuat produk baru.
                      </p>
                    )}
                    {(() => {
                      const conflictOrder = product.storage_source ? activeStorageBySource[product.storage_source] : null
                      if (!conflictOrder || String(conflictOrder.product_id) === String(product.id)) return null
                      return (
                        <p className="dashboard-product-renew-note">
                          Satu kategori dengan paket aktif <strong>{conflictOrder.title}</strong>. Melanjutkan akan membuka menu Ubah Paket (upgrade/downgrade), bukan membuat order baru.
                        </p>
                      )
                    })()}
                    <div className="dashboard-period-options" role="radiogroup" aria-label="Periode berlangganan">
                      {periods.map((period) => (
                        <button type="button" role="radio" aria-checked={selectedPeriod === period.id} className={`dashboard-period-option${selectedPeriod === period.id ? ' is-active' : ''}`} key={period.id} onClick={() => setSelectedPeriod(period.id)}>
                          <small>{period.label}</small>
                          <strong>{formatFullPrice(period.price, orderCurrency)}</strong>
                          <span>/ {period.unit}</span>
                        </button>
                      ))}
                    </div>
                    {selectedPeriod && (
                      <button className="dashboard-primary-action dashboard-product-next" type="button" disabled={isCartBusy} onClick={() => handleAddToCart(product)}>
                        {isCartBusy ? 'Menambahkan...' : 'Next'} <ArrowRight size={16} />
                      </button>
                    )}
                  </article>
                )
              })}
            </div>
            </>
          ) : (
            <div className="dashboard-empty-state"><span><PackagePlus size={22} /></span><strong>Belum ada produk</strong><p>Produk yang tersedia akan ditampilkan di sini.</p></div>
          )}
        </section>
      )
    }

    if (activePage === 'profile') {
      return (
        <section className="dashboard-page-panel dashboard-profile-page">
          <div className="dashboard-page-heading">
            <div className="dashboard-breadcrumb"><button type="button" onClick={() => openPage('dashboard')}>Ringkasan</button><span>/</span><strong>Profil</strong></div>
          </div>
          <div className="dashboard-profile-tabs" role="tablist" aria-label="Pengaturan profil">
            <button type="button" role="tab" aria-selected={profileTab === 'details'} className={profileTab === 'details' ? 'dashboard-profile-tab-active' : ''} onClick={() => setProfileTab('details')}>Detail</button>
            <button type="button" role="tab" aria-selected={profileTab === 'password'} className={profileTab === 'password' ? 'dashboard-profile-tab-active' : ''} onClick={() => setProfileTab('password')}>Ganti password</button>
          </div>
          {profileTab === 'details' && profileState === 'loading' ? (
            <div className="dashboard-profile-loading" role="status">Memuat detail profil...</div>
          ) : profileTab === 'details' && profileState === 'error' ? (
            <div className="dashboard-profile-load-error" role="alert">
              <p>{profileError}</p>
              <button type="button" className="dashboard-profile-retry" onClick={() => setProfileLoadAttempt((attempt) => attempt + 1)}>Coba lagi</button>
            </div>
          ) : profileTab === 'details' && profile ? (
            <form className="dashboard-profile-form" onSubmit={handleProfileUpdate}>
              <div className="dashboard-profile-form-heading">
                <h2>Perbarui detail</h2>
                <p>Jaga agar informasi pribadimu selalu terbaru.</p>
              </div>
              <div className="dashboard-profile-avatar-row">
                <span className="dashboard-avatar dashboard-avatar-large">{customerInitials}</span>
                <span>Avatar ditampilkan berdasarkan identitas akunmu.</span>
              </div>
              <div className="dashboard-profile-fields">
                <label className="dashboard-profile-field"><span>Nama depan <b>*</b></span><input name="first_name" defaultValue={profile.first_name || ''} required maxLength={100} /></label>
                <label className="dashboard-profile-field"><span>Nama belakang</span><input name="last_name" defaultValue={profile.last_name || ''} maxLength={100} /></label>
                <label className="dashboard-profile-field"><span>Email <b>*</b></span><input name="email" type="email" defaultValue={profile.email || ''} required maxLength={254} /></label>
                <label className="dashboard-profile-field"><span>Nomor telepon</span><input name="phone" type="tel" defaultValue={profile.phone || ''} placeholder="Nomor telepon" maxLength={32} pattern="[+0-9() .-]+" /></label>
                <label className="dashboard-profile-field dashboard-profile-field-wide"><span>Email tagihan</span><input name="billing_email" type="email" defaultValue={profile.billing_email || ''} maxLength={254} /><small>Pemberitahuan tagihan dikirim ke alamat ini. Biarkan kosong untuk memakai email akun.</small></label>
                <label className="dashboard-profile-field"><span>Tanggal lahir</span><input name="birthday" type="date" defaultValue={typeof profile.birthday === 'string' && /^\d{4}-\d{2}-\d{2}/.test(profile.birthday) ? profile.birthday.slice(0, 10) : ''} /></label>
                <label className="dashboard-profile-field"><span>Jenis kelamin</span><select name="gender" defaultValue={profile.gender || ''}><option value="">Pilih</option><option value="female">Perempuan</option><option value="male">Laki-laki</option><option value="other">Lainnya</option></select></label>
                <label className="dashboard-profile-field dashboard-profile-field-wide"><span>Nama perusahaan</span><input name="company" defaultValue={profile.company || ''} maxLength={255} /></label>
                <label className="dashboard-profile-field"><span>NPWP perusahaan</span><input name="company_vat" defaultValue={profile.company_vat || ''} maxLength={64} /></label>
                <label className="dashboard-profile-field"><span>Nomor perusahaan</span><input name="company_number" defaultValue={profile.company_number || ''} maxLength={64} /></label>
                <label className="dashboard-profile-field"><span>Alamat</span><input name="address_1" defaultValue={profile.address_1 || ''} maxLength={255} /></label>
                <label className="dashboard-profile-field"><span>Alamat 2</span><input name="address_2" defaultValue={profile.address_2 || ''} maxLength={255} /></label>
                <label className="dashboard-profile-field"><span>Kota</span><input name="city" defaultValue={profile.city || ''} maxLength={100} /></label>
                <label className="dashboard-profile-field"><span>Negara</span><select name="country" defaultValue={countryCodes.includes(profile.country?.toUpperCase()) ? profile.country.toUpperCase() : 'ID'}><option value="ID">Indonesia</option>{countryOptions.filter(({ code }) => code !== 'ID').map(({ code, name }) => <option key={code} value={code}>{name}</option>)}</select></label>
                <label className="dashboard-profile-field"><span>Provinsi</span><input name="state" defaultValue={profile.state || ''} maxLength={100} /></label>
                <label className="dashboard-profile-field"><span>Kode pos</span><input name="postcode" defaultValue={profile.postcode || ''} maxLength={32} /></label>
                <label className="dashboard-profile-field dashboard-profile-field-wide"><span>Zona waktu</span><select name="timezone" defaultValue={profile.timezone || 'Asia/Makassar'}>{profile.timezone && !['Asia/Makassar', 'Asia/Jakarta', 'Asia/Jayapura', 'UTC'].includes(profile.timezone) && <option value={profile.timezone}>{profile.timezone}</option>}<option value="Asia/Makassar">Asia/Makassar</option><option value="Asia/Jakarta">Asia/Jakarta</option><option value="Asia/Jayapura">Asia/Jayapura</option><option value="UTC">UTC</option></select><small>Digunakan untuk menampilkan tanggal dan waktu lokal.</small></label>
              </div>
              <button className="dashboard-primary-action" type="submit" disabled={isSavingProfile}>{isSavingProfile ? 'Menyimpan...' : <><UserRound size={15} /> Perbarui profil</>}</button>
            </form>
          ) : profileTab === 'password' ? (
            <form className="dashboard-password-form" onSubmit={handlePasswordUpdate}>
              <div className="dashboard-profile-form-heading">
                <h2>Ganti password</h2>
                <p>Gunakan password yang kuat dan belum pernah dipakai sebelumnya.</p>
              </div>
              <label className="dashboard-profile-field dashboard-profile-field-wide"><span>Password saat ini <b>*</b></span><input name="current_password" type="password" autoComplete="current-password" required /></label>
              <label className="dashboard-profile-field dashboard-profile-field-wide"><span>Password baru <b>*</b></span><input name="new_password" type="password" autoComplete="new-password" minLength={8} required /><small>Minimal 8 karakter, dengan 1 huruf uppercase, 1 huruf lowercase, dan 1 simbol.</small></label>
              <label className="dashboard-profile-field dashboard-profile-field-wide"><span>Konfirmasi password baru <b>*</b></span><input name="confirm_password" type="password" autoComplete="new-password" minLength={8} required /></label>
              <button className="dashboard-primary-action" type="submit" disabled={isChangingPassword}>{isChangingPassword ? 'Menyimpan...' : <><ShieldCheck size={15} /> Simpan password</>}</button>
              <p className="dashboard-profile-api-note">Password baru harus memenuhi semua kriteria sebelum disimpan.</p>
            </form>
          ) : null}
        </section>
      )
    }

    if (activePage === 'orders') {
      return (
        <section className="dashboard-page-panel">
          <div className="dashboard-page-heading">
            <div><span className="dashboard-section-kicker">PESANAN</span><h2>Mulai order baru</h2><p>Pilih produk, atur layanan, lalu lanjutkan ke pembayaran.</p></div>
          </div>
          <div className="dashboard-order-steps">
            {[
              ['Pilih produk', '3 produk tersedia', PackagePlus],
              ['Konfigurasi produk', 'Sesuaikan kebutuhan layanan', Settings2],
              ['Keranjang', '1 item dalam keranjang', ShoppingCart],
              ['Pembayaran', 'Pilih metode pembayaran', CreditCard],
            ].map(([title, detail, Icon], index) => (
              <button className="dashboard-order-step" type="button" key={title} onClick={() => setNotice('Langkah pemesanan akan terhubung ke FossBilling.')}>
                <Icon size={18} />
                <span><strong>{title}</strong><small>{detail}</small></span>
                {index === 0 && <span className="dashboard-step-count">3 produk</span>}
                <ChevronRight className="dashboard-step-chevron" size={16} />
              </button>
            ))}
          </div>
          <p className="dashboard-powered-by">Proses pemesanan akan menggunakan sistem FossBilling.</p>
        </section>
      )
    }

    if (activePage === 'support') {
      if (activeTicketId) {
        const formatTicketDate = (value) => {
          const date = value ? new Date(`${String(value).replace(' ', 'T')}Z`) : null
          return date && !Number.isNaN(date.getTime())
            ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(date)
            : value || '-'
        }
        const ticketStatusLabels = { open: 'Terbuka', on_hold: 'Ditunda', closed: 'Ditutup' }
        const ticketStatus = ticket ? ticket.status.toLowerCase() : ''
        const ticketStatusLabel = ticketStatusLabels[ticketStatus]
          || ticketStatus.replace(/[_-]/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())

        return (
          <section className="dashboard-page-panel">
            <div className="dashboard-page-heading dashboard-page-heading-action">
              <div><span className="dashboard-section-kicker">BANTUAN PELANGGAN</span><h2>Tiket #{activeTicketId}</h2></div>
              <div className="dashboard-ticket-actions">
                {ticketStatus !== 'closed' && ticket ? (
                  <>
                    <button className="dashboard-primary-action" type="button" onClick={() => openReply()}>Balas</button>
                    <button className="dashboard-profile-retry" type="button" onClick={handleTicketClose} disabled={isClosingTicket}>{isClosingTicket ? 'Menutup...' : 'Tutup tiket'}</button>
                  </>
                ) : null}
                <button className="dashboard-profile-retry" type="button" onClick={() => { setActiveTicketId(null); setTicket(null); setReplyOpen(false); setReplyText('') }}>Kembali</button>
              </div>
            </div>
            {ticketState === 'loading' ? (
              <div className="dashboard-profile-loading" role="status">Memuat tiket...</div>
            ) : ticketState === 'error' ? (
              <div className="dashboard-profile-load-error" role="alert">
                <p>{ticketError}</p>
                <button type="button" className="dashboard-profile-retry" onClick={() => { const id = activeTicketId; setActiveTicketId(null); setTimeout(() => setActiveTicketId(id), 0) }}>Coba lagi</button>
              </div>
            ) : ticket ? (
              <>
                <dl className="dashboard-ticket-meta">
                  <div><dt>Helpdesk</dt><dd>{ticket.helpdesk || '-'}</dd></div>
                  <div><dt>Status</dt><dd><span className={`dashboard-status ${ticketStatus === 'open' ? 'status-active' : ticketStatus === 'on_hold' ? 'status-pending' : 'status-closed'}`}><i />{ticketStatusLabel}</span></dd></div>
                  <div><dt>Dibuka</dt><dd>{formatTicketDate(ticket.created_at)}</dd></div>
                </dl>
                <div className="dashboard-ticket-messages">
                  {ticket.messages.map((message) => (
                    <article className={`dashboard-ticket-message${message.is_staff ? ' is-staff' : ''}`} key={message.id}>
                      <header>
                        <strong>{message.author || (message.is_staff ? 'Tim dukungan' : 'Kamu')}</strong>
                        <span className="dashboard-ticket-role">{message.is_staff ? 'Operator' : 'Kamu'}</span>
                        <small>pada {formatTicketDate(message.created_at)}</small>
                        <span className="dashboard-ticket-number">#{message.id}</span>
                        {ticketStatus !== 'closed' ? <button className="dashboard-ticket-quote" type="button" onClick={() => openReply(message.content)} aria-label={`Kutip pesan #${message.id}`} title="Kutip balasan"><Quote size={14} /></button> : null}
                      </header>
                      <p>{message.content}</p>
                    </article>
                  ))}
                </div>
                {replyOpen && ticketStatus !== 'closed' ? (
                  <form className="dashboard-ticket-reply" onSubmit={handleTicketReply}>
                    <textarea id="ticket-reply-text" rows={6} value={replyText} onChange={(event) => setReplyText(event.target.value)} placeholder="Tulis balasan..." required />
                    <div>
                      <button className="dashboard-primary-action" type="submit" disabled={isReplying || replyText.trim() === ''}>{isReplying ? 'Mengirim...' : 'Kirim'}</button>
                      <button className="dashboard-profile-retry" type="button" onClick={() => { setReplyOpen(false); setReplyText('') }}>Batal</button>
                    </div>
                  </form>
                ) : null}
                {ticketStatus === 'closed' ? <p className="dashboard-ticket-closed" role="status">Tiket ini sudah ditutup dan tidak dapat dibuka kembali.</p> : null}
              </>
            ) : null}
          </section>
        )
      }

      return (
        <section className="dashboard-page-panel">
          <div className="dashboard-page-heading dashboard-page-heading-action">
            <div><span className="dashboard-section-kicker">BANTUAN PELANGGAN</span><h2>Tiket dukungan</h2><p>Ada pertanyaan? Tim kami siap membantu.</p></div>
            <button className="dashboard-primary-action" type="button" onClick={() => { setTicketRelOrder(null); setTicketModalOpen(true) }}><LifeBuoy size={16} /> Tiket baru</button>
          </div>
          {ticketListState === 'loading' || ticketListState === 'idle' ? (
            <div className="dashboard-profile-loading" role="status">Memuat tiket...</div>
          ) : ticketListState === 'error' ? (
            <div className="dashboard-profile-load-error" role="alert">
              <p>{ticketListError}</p>
              <button type="button" className="dashboard-profile-retry" onClick={() => setTicketListAttempt((attempt) => attempt + 1)}>Coba lagi</button>
            </div>
          ) : ticketList.length === 0 ? (
            <div className="dashboard-empty-state"><span><LifeBuoy size={22} /></span><strong>Belum ada tiket dukungan</strong><p>Tiket yang kamu buat akan muncul di halaman ini.</p></div>
          ) : (
            <div className="dashboard-table-wrap dashboard-wide-table">
              <table>
                <thead><tr><th>ID</th><th>SUBJEK</th><th>HELPDESK</th><th>STATUS</th><th>DIKIRIM</th><th>AKSI</th></tr></thead>
                <tbody>{ticketList.map((item) => {
                  const itemStatus = item.status.toLowerCase()
                  const itemStatusLabel = { open: 'Terbuka', on_hold: 'Ditunda', closed: 'Ditutup' }[itemStatus]
                    || itemStatus.replace(/[_-]/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
                  const openItem = () => { markTicketRead(item.id); setTicket(null); setReplyOpen(false); setReplyText(''); setActiveTicketId(item.id) }
                  return (
                    <tr key={item.id}>
                      <td>#{item.id}</td>
                      <td><button className={`dashboard-ticket-link${unreadTicketIds.has(String(item.id)) ? ' is-unread' : ''}`} type="button" onClick={openItem}>{unreadTicketIds.has(String(item.id)) && <i className="dashboard-unread-dot" aria-label="Belum dibaca" />}{item.subject}</button></td>
                      <td>{item.helpdesk || '-'}</td>
                      <td><span className={`dashboard-status ${itemStatus === 'open' ? 'status-active' : itemStatus === 'on_hold' ? 'status-pending' : 'status-closed'}`}><i />{itemStatusLabel}</span></td>
                      <td>{formatRelativeTime(item.created_at)}</td>
                      <td><button className="dashboard-profile-retry" type="button" onClick={openItem}>{itemStatus === 'closed' ? 'Lihat' : 'Balas'}</button></td>
                    </tr>
                  )
                })}</tbody>
              </table>
            </div>
          )}
        </section>
      )
    }

    if (activePage === 'services') {
      if (serviceDetail) {
        const svc = serviceDetail
        const svcStatus = String(svc.status || '').toLowerCase()
        const svcCurrency = typeof svc.currency === 'string' && /^[A-Za-z]{3}$/.test(svc.currency)
          ? svc.currency.toUpperCase()
          : 'IDR'
        const svcPeriodName = servicePeriodLabel(svc.period)
        const svcTotal = svc.total !== null && svc.total !== undefined && svc.total !== '' && Number.isFinite(Number(svc.total))
          ? Number(svc.total)
          : (svc.price !== null && svc.price !== undefined && svc.price !== '' && Number.isFinite(Number(svc.price)) ? Number(svc.price) : null)
        const svcPriceLabel = svcTotal !== null
          ? `${formatFullPrice(svcTotal, svcCurrency)}${svcPeriodName ? ` / ${svcPeriodName}` : ''}`
          : '-'

        const svcParseDate = (value) => {
          if (!value) return null
          const date = new Date(String(value).replace(' ', 'T'))
          return Number.isNaN(date.getTime()) ? null : date
        }
        const svcFormatDate = (value) => {
          const date = svcParseDate(value)
          return date
            ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(date)
            : (value || '-')
        }
        const svcStartOfToday = new Date()
        svcStartOfToday.setHours(0, 0, 0, 0)
        const svcExpiry = svcParseDate(svc.expires_at)
        const svcDaysLeft = svcExpiry
          ? Math.ceil((svcExpiry - svcStartOfToday) / 86400000)
          : null
        const svcIsExpired = svcDaysLeft !== null && svcDaysLeft < 0

        const svcPaidStatuses = ['paid', 'active']
        const svcCancelledStatuses = ['canceled', 'cancelled']
        const svcPendingStatuses = ['pending', 'pending_setup', 'unpaid', 'awaiting_payment']
        const svcExpiredStatuses = ['expired', 'overdue', 'failed', 'failed_setup']
        const svcFallbackLabel = svcStatus.replace(/[_-]/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
        let svcStatusLabel = svcFallbackLabel || 'Tidak diketahui'
        let svcStatusTone = 'status-closed'
        if (svcPaidStatuses.includes(svcStatus)) {
          svcStatusLabel = svcIsExpired ? 'Kedaluwarsa' : 'Aktif'
          svcStatusTone = svcIsExpired ? 'status-closed' : 'status-active'
        } else if (svcCancelledStatuses.includes(svcStatus)) {
          svcStatusLabel = 'Dibatalkan'
        } else if (svcExpiredStatuses.includes(svcStatus) || (svcIsExpired && svcPendingStatuses.includes(svcStatus))) {
          svcStatusLabel = 'Kedaluwarsa'
        } else if (svcPendingStatuses.includes(svcStatus)) {
          svcStatusLabel = 'Menunggu pembayaran'
          svcStatusTone = 'status-pending'
        } else if (svcStatus === 'suspended') {
          svcStatusLabel = 'Ditangguhkan'
        }

        return (
          <section className="dashboard-page-panel">
            <div className="dashboard-page-heading dashboard-invoice-detail-heading">
              <div>
                <nav className="dashboard-breadcrumb" aria-label="Navigasi">
                  <button type="button" onClick={() => setServiceDetail(null)}>
                    <ArrowLeft size={13} /> Layanan
                  </button>
                  <ChevronRight size={13} />
                  <strong>#{svc.id}</strong>
                </nav>
                <h2>Ringkasan Layanan</h2>
                <p>Detail order #{svc.id} — {svc.title}.</p>
              </div>
              <div className="dashboard-invoice-detail-actions">
                {!svcCancelledStatuses.includes(svcStatus) && svcStatus !== 'suspended' && (
                  <button type="button" className="dashboard-outline-action" onClick={() => openRenew(svc)}>
                    <RefreshCw size={15} /> Perpanjang
                  </button>
                )}
                {svc.unpaid_invoice_id && (
                  <button type="button" className="dashboard-outline-action" onClick={() => openPage('invoices')}>
                    <FileText size={15} /> Lihat Tagihan
                  </button>
                )}
                {svc.storage?.group && (
                  <button type="button" className="dashboard-outline-action" onClick={() => openStoragePlan(svc)}>
                    <RefreshCw size={15} /> Ubah Paket
                  </button>
                )}
                <button
                  type="button"
                  className="dashboard-outline-action"
                  onClick={() => { setTicketRelOrder(svc); setTicketModalOpen(true) }}
                >
                  <LifeBuoy size={15} /> Buka Tiket Bantuan
                </button>
              </div>
            </div>

            <div className="dashboard-invoice-summary">
              <div className="dashboard-invoice-summary-header">
                <div className="dashboard-invoice-summary-meta">
                  <div className="dashboard-invoice-meta-row">
                    <span>Nomor Order</span>
                    <strong>#{svc.id}</strong>
                  </div>
                  <div className="dashboard-invoice-meta-row">
                    <span>Produk / Layanan</span>
                    <strong>{svc.title}</strong>
                  </div>
                  <div className="dashboard-invoice-meta-row">
                    <span>Status</span>
                    <span className={`dashboard-status ${svcStatusTone}`}><i />{svcStatusLabel}</span>
                  </div>
                  <div className="dashboard-invoice-meta-row">
                    <span>Periode</span>
                    <strong>{svcPeriodName || svc.period || '-'}</strong>
                  </div>
                  <div className="dashboard-invoice-meta-row">
                    <span>Harga</span>
                    <strong>{svcPriceLabel}</strong>
                  </div>
                  <div className="dashboard-invoice-meta-row">
                    <span>Tiket Dukungan Aktif</span>
                    <strong>
                      {Number(svc.active_tickets) > 0 ? (
                        <button
                          type="button"
                          className="dashboard-text-action"
                          onClick={() => openPage('support')}
                        >
                          {svc.active_tickets}
                        </button>
                      ) : (
                        svc.active_tickets ?? 0
                      )}
                    </strong>
                  </div>
                </div>
                <div className="dashboard-invoice-parties">
                  <div className="dashboard-invoice-party">
                    <small>PERIODE AKTIF</small>
                    <strong>{svcFormatDate(svc.activated_at)}</strong>
                    <span>s/d {svcFormatDate(svc.expires_at)}</span>
                    {svcDaysLeft !== null && (
                      <span className={svcIsExpired ? 'dashboard-service-days dashboard-service-days-expired' : 'dashboard-service-days'}>
                        {svcIsExpired
                          ? `Kedaluwarsa ${Math.abs(svcDaysLeft)} hari yang lalu`
                          : svcDaysLeft === 0
                            ? 'Berakhir hari ini'
                            : `${svcDaysLeft} hari lagi`}
                      </span>
                    )}
                  </div>
                  <div className="dashboard-invoice-party">
                    <small>INFORMASI ORDER</small>
                    <span>Dibuat: {svcFormatDate(svc.created_at)}</span>
                    {svc.canceled_at && <span>Dibatalkan: {svcFormatDate(svc.canceled_at)}</span>}
                    {svc.reason && <span>Alasan: {svc.reason}</span>}
                  </div>
                </div>
              </div>

              {svc.notes && (
                <div className="dashboard-invoice-notes">
                  <small>Catatan</small>
                  <p>{svc.notes}</p>
                </div>
              )}
            </div>
          </section>
        )
      }

      const startOfTodaySort = new Date()
      startOfTodaySort.setHours(0, 0, 0, 0)
      const serviceStatusRank = (service) => {
        const status = String(service.status || '').toLowerCase()
        if (['canceled', 'cancelled'].includes(status)) return 2
        if (status === 'active' || status === 'paid') {
          const expiry = service.expires_at ? new Date(String(service.expires_at).replace(' ', 'T')) : null
          const expired = expiry && !Number.isNaN(expiry.getTime()) && expiry < startOfTodaySort
          return expired ? 1 : 0
        }
        return 1
      }
      const sortedServiceOrders = [...serviceOrders].sort((a, b) => {
        const rankDiff = serviceStatusRank(a) - serviceStatusRank(b)
        if (rankDiff !== 0) return rankDiff
        const aExp = a.expires_at ? new Date(String(a.expires_at).replace(' ', 'T')).getTime() : Number.MAX_SAFE_INTEGER
        const bExp = b.expires_at ? new Date(String(b.expires_at).replace(' ', 'T')).getTime() : Number.MAX_SAFE_INTEGER
        if (aExp !== bExp) return aExp - bExp
        return Number(b.id) - Number(a.id)
      })
      const pageCount = Math.ceil(sortedServiceOrders.length / servicesPerPage)
      const visibleOrders = sortedServiceOrders.slice((servicePage - 1) * servicesPerPage, servicePage * servicesPerPage)
      return (
        <section className="dashboard-page-panel">
          <div className="dashboard-page-heading"><div><span className="dashboard-section-kicker">AKUN PELANGGAN</span><h2>Layanan</h2><p>Kelola layanan dan lihat jadwal perpanjanganmu.</p></div></div>
          {serviceState === 'loading' ? (
            <div className="dashboard-profile-loading" role="status">Memuat daftar layanan...</div>
          ) : serviceState === 'error' ? (
            <div className="dashboard-profile-load-error" role="alert">
              <p>{serviceError}</p>
              <button type="button" className="dashboard-profile-retry" onClick={() => setServiceLoadAttempt((attempt) => attempt + 1)}>Coba lagi</button>
            </div>
          ) : (
            <>
              <div className="dashboard-table-wrap dashboard-wide-table">
                <table>
                  <thead><tr><th>ORDER</th><th>PRODUK / LAYANAN</th><th>HARGA</th><th>JATUH TEMPO</th><th>STATUS</th><th>AKSI</th></tr></thead>
                  <tbody>{visibleOrders.length ? visibleOrders.map((service) => {
                    const status = String(service.status || '').toLowerCase()
                    const currency = typeof service.currency === 'string' && /^[A-Za-z]{3}$/.test(service.currency)
                      ? service.currency.toUpperCase()
                      : ''
                    const priceValue = service.price === null || service.price === undefined || service.price === ''
                      ? null
                      : Number(service.price)
                    const periodName = servicePeriodLabel(service.period)
                    const priceLabel = Number.isFinite(priceValue)
                      ? `${formatFullPrice(priceValue, currency || 'IDR')}${periodName ? ` / ${periodName}` : ''}`
                      : '-'
                    const dueDate = service.expires_at
                      ? new Date(String(service.expires_at).replace(' ', 'T'))
                      : null
                    const dueValid = dueDate && !Number.isNaN(dueDate.getTime())
                    const dueLabel = dueValid
                      ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(dueDate)
                      : service.expires_at || '-'
                    const startOfToday = new Date()
                    startOfToday.setHours(0, 0, 0, 0)
                    const isPastDue = Boolean(dueValid) && dueDate < startOfToday
                    const pendingStatuses = ['pending', 'pending_setup', 'unpaid', 'awaiting_payment']
                    const paidStatuses = ['paid', 'active']
                    const cancelledStatuses = ['canceled', 'cancelled']
                    const expiredStatuses = ['expired', 'overdue', 'failed', 'failed_setup']
                    const fallbackLabel = status.replace(/[_-]/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())

                    let statusLabel = fallbackLabel || 'Tidak diketahui'
                    let statusTone = 'status-closed'
                    if (paidStatuses.includes(status)) {
                      statusLabel = 'Aktif'
                      statusTone = 'status-active'
                    } else if (cancelledStatuses.includes(status)) {
                      statusLabel = 'Dibatalkan'
                    } else if (expiredStatuses.includes(status) || (isPastDue && pendingStatuses.includes(status))) {
                      statusLabel = 'Kedaluwarsa'
                    } else if (pendingStatuses.includes(status)) {
                      statusLabel = 'Menunggu pembayaran'
                      statusTone = 'status-pending'
                    } else if (status === 'suspended') {
                      statusLabel = 'Ditangguhkan'
                    }

                    return (
                      <tr key={service.id}>
                        <td><button className="dashboard-text-action" type="button" onClick={() => setServiceDetail(service)}>#{service.id}</button></td>
                        <td>{service.title}</td><td>{priceLabel}</td><td>{dueLabel}</td>
                        <td><span className={`dashboard-status ${statusTone}`}><i />{statusLabel}</span></td>
                        <td><button className="dashboard-outline-action" type="button" onClick={() => setServiceDetail(service)}>Kelola</button></td>
                      </tr>
                    )
                  }) : <tr><td className="dashboard-table-empty" colSpan="6">Belum ada layanan.</td></tr>}</tbody>
                </table>
              </div>
              {pageCount > 1 && (
                <div className="dashboard-pagination">
                  <span>Halaman {servicePage} dari {pageCount}</span>
                  <div>
                    <button type="button" className="dashboard-outline-action" onClick={() => setServicePage((page) => page - 1)} disabled={servicePage === 1}>Sebelumnya</button>
                    <button type="button" className="dashboard-outline-action" onClick={() => setServicePage((page) => page + 1)} disabled={servicePage === pageCount}>Selanjutnya</button>
                  </div>
                </div>
              )}
            </>
          )}
        </section>
      )
    }

    if (activePage === 'invoices') {
      // ── Invoice detail sub-page ──────────────────────────────────────────────
      if (invoiceDetail !== null) {
        const inv = invoiceDetail
        const currency = typeof inv.currency === 'string' && /^[A-Za-z]{3}$/.test(inv.currency)
          ? inv.currency.toUpperCase()
          : 'IDR'
        const { label: statusLabel, tone: statusTone } = invoiceStatusDisplay(inv.status)
        const lines = Array.isArray(inv.lines) ? inv.lines : []

        const handlePdfDownload = () => {
          downloadInvoicePdf(inv.id, inv.number)
        }

        const handlePrint = () => {
          window.print()
        }

        return (
          <section className="dashboard-page-panel">
            <div className="dashboard-page-heading dashboard-invoice-detail-heading">
              <div>
                <nav className="dashboard-breadcrumb" aria-label="Navigasi">
                  <button type="button" onClick={() => { setInvoiceDetail(null); setInvoiceDetailState('idle'); setInvoiceDetailError('') }}>
                    <ArrowLeft size={13} /> Tagihan
                  </button>
                  <ChevronRight size={13} />
                  <strong>{inv.number || `#${inv.id}`}</strong>
                </nav>
                <h2>Ringkasan Tagihan</h2>
                <p>Rincian tagihan {inv.number || `#${inv.id}`}.</p>
              </div>
              <div className="dashboard-invoice-detail-actions no-print">
                <button
                  type="button"
                  className="dashboard-outline-action"
                  onClick={handlePdfDownload}
                  disabled={isPdfDownloading}
                  title="Unduh PDF"
                >
                  <ArrowDownToLine size={15} />
                  {isPdfDownloading ? 'Mengunduh...' : 'Unduh PDF'}
                </button>
                <button
                  type="button"
                  className="dashboard-outline-action"
                  onClick={handlePrint}
                  title="Cetak tagihan"
                >
                  <FileText size={15} />
                  Cetak
                </button>
              </div>
            </div>

            <div className="dashboard-invoice-summary">
              {/* Header info */}
              <div className="dashboard-invoice-summary-header">
                <div className="dashboard-invoice-summary-meta">
                  <div className="dashboard-invoice-meta-row">
                    <span>Nomor Tagihan</span>
                    <strong>{inv.number || `#${inv.id}`}</strong>
                  </div>
                  <div className="dashboard-invoice-meta-row">
                    <span>Status</span>
                    <span className={`dashboard-status ${statusTone}`}><i />{statusLabel}</span>
                  </div>
                  <div className="dashboard-invoice-meta-row">
                    <span>Tanggal Tagihan</span>
                    <strong>{formatInvoiceDate(inv.created_at)}</strong>
                  </div>
                  {inv.due_at && (
                    <div className="dashboard-invoice-meta-row">
                      <span>Jatuh Tempo</span>
                      <strong>{formatInvoiceDate(inv.due_at)}</strong>
                    </div>
                  )}
                  {inv.paid_at && (
                    <div className="dashboard-invoice-meta-row">
                      <span>Tanggal Lunas</span>
                      <strong>{formatInvoiceDate(inv.paid_at)}</strong>
                    </div>
                  )}
                </div>
                {/* Seller / Buyer */}
                <div className="dashboard-invoice-parties">
                  {inv.seller && (
                    <div className="dashboard-invoice-party">
                      <small>DARI</small>
                      {inv.seller.company && <strong>{inv.seller.company}</strong>}
                      {inv.seller.address && <span>{inv.seller.address}</span>}
                      {inv.seller.phone && <span>{inv.seller.phone}</span>}
                      {inv.seller.email && <span>{inv.seller.email}</span>}
                    </div>
                  )}
                  {inv.buyer && (
                    <div className="dashboard-invoice-party">
                      <small>KEPADA</small>
                      {(inv.buyer.first_name || inv.buyer.last_name) && (
                        <strong>{[inv.buyer.first_name, inv.buyer.last_name].filter(Boolean).join(' ')}</strong>
                      )}
                      {inv.buyer.company && <span>{inv.buyer.company}</span>}
                      {inv.buyer.email && <span>{inv.buyer.email}</span>}
                      {inv.buyer.phone && <span>{inv.buyer.phone}</span>}
                    </div>
                  )}
                </div>
              </div>

              {/* Line items */}
              {lines.length > 0 && (
                <div className="dashboard-invoice-lines">
                  <table>
                    <thead>
                      <tr>
                        <th>Deskripsi</th>
                        <th>Qty</th>
                        <th>Harga Satuan</th>
                        <th>Total</th>
                      </tr>
                    </thead>
                    <tbody>
                      {lines.map((line, idx) => (
                        <tr key={idx}>
                          <td>
                            <strong>{line.title || '-'}</strong>
                            {line.period && <small>{servicePeriodLabel(line.period) || line.period}</small>}
                          </td>
                          <td>{line.quantity ?? 1}</td>
                          <td>{formatFullPrice(line.price, currency)}</td>
                          <td>{formatFullPrice(line.total, currency)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}

              {/* Totals */}
              <div className="dashboard-invoice-totals">
                {inv.subtotal !== null && inv.subtotal !== undefined && inv.subtotal !== inv.total && (
                  <div className="dashboard-invoice-total-row">
                    <span>Subtotal</span>
                    <span>{formatFullPrice(inv.subtotal, currency)}</span>
                  </div>
                )}
                {inv.tax !== null && inv.tax !== undefined && inv.tax > 0 && (
                  <div className="dashboard-invoice-total-row">
                    <span>{inv.taxname || 'Pajak'}{inv.taxrate ? ` (${inv.taxrate}%)` : ''}</span>
                    <span>{formatFullPrice(inv.tax, currency)}</span>
                  </div>
                )}
                <div className="dashboard-invoice-total-row dashboard-invoice-grand-total">
                  <span>Total</span>
                  <strong>{formatFullPrice(inv.total, currency)}</strong>
                </div>
              </div>

              {inv.notes && (
                <div className="dashboard-invoice-notes">
                  <small>Catatan</small>
                  <p>{inv.notes}</p>
                </div>
              )}
            </div>

            {/* Bottom action bar (no-print) */}
            <div className="dashboard-invoice-bottom-actions no-print">
              <button
                type="button"
                className="dashboard-outline-action"
                onClick={() => { setInvoiceDetail(null); setInvoiceDetailState('idle'); setInvoiceDetailError('') }}
              >
                <ArrowLeft size={15} /> Kembali ke Tagihan
              </button>
              <button
                type="button"
                className="dashboard-outline-action"
                onClick={handlePdfDownload}
                disabled={isPdfDownloading}
              >
                <ArrowDownToLine size={15} />
                {isPdfDownloading ? 'Mengunduh...' : 'Unduh PDF'}
              </button>
              <button
                type="button"
                className="dashboard-outline-action"
                onClick={handlePrint}
              >
                <FileText size={15} /> Cetak
              </button>
            </div>
          </section>
        )
      }

      // ── Invoice detail loading / error state ─────────────────────────────────
      if (invoiceDetailState === 'loading') {
        return (
          <section className="dashboard-page-panel">
            <div className="dashboard-profile-loading" role="status">Memuat rincian tagihan...</div>
          </section>
        )
      }
      if (invoiceDetailState === 'error') {
        return (
          <section className="dashboard-page-panel">
            <div className="dashboard-profile-load-error" role="alert">
              <p>{invoiceDetailError}</p>
              <button type="button" className="dashboard-profile-retry" onClick={() => { setInvoiceDetailState('idle'); setInvoiceDetailError('') }}>Kembali</button>
            </div>
          </section>
        )
      }

      // ── Invoice list ─────────────────────────────────────────────────────────
      const startOfToday = new Date()
      startOfToday.setHours(0, 0, 0, 0)
      const invoiceIsPastDue = (invoice) => {
        if (String(invoice.status || '').toLowerCase() !== 'unpaid' || !invoice.due_at) return false
        const dueDate = new Date(String(invoice.due_at).replace(' ', 'T'))
        return !Number.isNaN(dueDate.getTime()) && dueDate < startOfToday
      }
      const invoiceStatusFilters = [
        { label: 'Menunggu', statuses: ['unpaid'], exclude: invoiceIsPastDue },
        { label: 'Lunas', statuses: ['paid'] },
        { label: 'Dikembalikan', statuses: ['refunded'] },
        { label: 'Dibatalkan', statuses: ['canceled'], include: (invoice) => invoiceIsPastDue(invoice) },
      ]
      const activeFilter = invoiceStatusFilters.find((filter) => filter.label === invoiceFilter) || invoiceStatusFilters[0]
      const filteredInvoices = invoiceRecords.filter((invoice) => {
        const status = String(invoice.status || '').toLowerCase()
        if (activeFilter.exclude?.(invoice)) return false
        return activeFilter.statuses.includes(status) || Boolean(activeFilter.include?.(invoice))
      })

      return (
        <section className="dashboard-page-panel">
          <div className="dashboard-page-heading"><div><span className="dashboard-section-kicker">PEMBAYARAN</span><h2>Tagihan</h2><p>Lihat status dan riwayat tagihan akunmu.</p></div></div>
          <div className="dashboard-filter-tabs" role="tablist" aria-label="Filter tagihan">
            {invoiceStatusFilters.map((filter) => <button type="button" role="tab" aria-selected={invoiceFilter === filter.label} className={invoiceFilter === filter.label ? 'dashboard-filter-active' : ''} key={filter.label} onClick={() => { setInvoiceFilter(filter.label); setInvoicePage(1) }}>{filter.label}</button>)}
          </div>
          {invoiceState === 'loading' ? (
            <div className="dashboard-profile-loading" role="status">Memuat daftar tagihan...</div>
          ) : invoiceState === 'error' ? (
            <div className="dashboard-profile-load-error" role="alert">
              <p>{invoiceError}</p>
              <button type="button" className="dashboard-profile-retry" onClick={() => setInvoiceLoadAttempt((attempt) => attempt + 1)}>Coba lagi</button>
            </div>
          ) : (() => {
            const invoicesPerPage = 10
            const pageCount = Math.ceil(filteredInvoices.length / invoicesPerPage)
            const safePage = Math.min(invoicePage, pageCount || 1)
            const visibleInvoices = filteredInvoices.slice((safePage - 1) * invoicesPerPage, safePage * invoicesPerPage)
            return (
              <>
                <div className="dashboard-table-wrap dashboard-wide-table">
                  <table>
                    <thead><tr><th>NOMOR</th><th>TANGGAL TAGIHAN</th><th>JATUH TEMPO</th><th>TOTAL</th><th>STATUS</th><th>AKSI</th></tr></thead>
                    <tbody>{visibleInvoices.length ? visibleInvoices.map((invoice) => {
                      const status = String(invoice.status || '').toLowerCase()
                      const currency = typeof invoice.currency === 'string' && /^[A-Za-z]{3}$/.test(invoice.currency)
                        ? invoice.currency.toUpperCase()
                        : 'IDR'
                      const amountLabel = invoice.total === null || invoice.total === undefined
                        ? '-'
                        : formatFullPrice(invoice.total, currency)
                      const dueDate = invoice.due_at ? new Date(String(invoice.due_at).replace(' ', 'T')) : null
                      const dueValid = dueDate && !Number.isNaN(dueDate.getTime())
                      const dueLabel = formatInvoiceDate(invoice.due_at)
                      const isPastDue = status === 'unpaid' && dueValid && dueDate < startOfToday

                      let statusLabel = 'Menunggu pembayaran'
                      let statusTone = 'status-pending'
                      if (status === 'paid') {
                        statusLabel = 'Lunas'
                        statusTone = 'status-paid'
                      } else if (status === 'refunded') {
                        statusLabel = 'Dikembalikan'
                        statusTone = 'status-closed'
                      } else if (status === 'canceled' || status === 'cancelled') {
                        statusLabel = 'Dibatalkan'
                        statusTone = 'status-closed'
                      } else if (status === 'unpaid' && isPastDue) {
                        statusLabel = 'Kedaluwarsa'
                        statusTone = 'status-closed'
                      }
                      const isPayable = status === 'unpaid'

                      return (
                        <tr key={invoice.id}>
                          <td><strong>{invoice.number || `#${invoice.id}`}</strong>{invoice.title ? <small>{invoice.title}</small> : null}</td>
                          <td>{formatInvoiceDate(invoice.created_at)}</td>
                          <td>{dueLabel}</td>
                          <td className="invoice-amount">{amountLabel}</td>
                          <td><span className={`dashboard-status ${statusTone}`}><i />{statusLabel}</span></td>
                          <td>
                            <button
                              className="dashboard-outline-action"
                              type="button"
                              onClick={() => {
                                if (isPayable && !isPastDue) {
                                  handleOpenInvoicePay(invoice)
                                } else {
                                  openInvoiceDetail(invoice)
                                }
                              }}
                              disabled={isCheckingInvoicePayment}
                            >{isPayable && !isPastDue ? (isCheckingInvoicePayment ? 'Memeriksa...' : 'Bayar') : 'Lihat'}</button>
                          </td>
                        </tr>
                      )
                    }) : <tr><td className="dashboard-table-empty" colSpan="6">Belum ada tagihan dengan status ini.</td></tr>}</tbody>
                  </table>
                </div>
                {pageCount > 1 && (
                  <div className="dashboard-pagination">
                    <span>Halaman {safePage} dari {pageCount}</span>
                    <div>
                      <button type="button" className="dashboard-outline-action" onClick={() => setInvoicePage((p) => p - 1)} disabled={safePage === 1}>Sebelumnya</button>
                      <button type="button" className="dashboard-outline-action" onClick={() => setInvoicePage((p) => p + 1)} disabled={safePage === pageCount}>Selanjutnya</button>
                    </div>
                  </div>
                )}
              </>
            )
          })()}
        </section>
      )
    }

    if (activePage === 'emails') {
      const emailLoading = emailState === 'idle' || emailState === 'loading'
      const selectedEmail = emailRecords.find((email) => email.id === selectedEmailId) || null
      const emailBusy = emailBusyId !== ''
      return (
        <section className="dashboard-page-panel">
          <div className="dashboard-page-heading"><div><span className="dashboard-section-kicker">RIWAYAT AKUN</span><h2>Email</h2><p>Salinan email yang dikirim untuk akunmu akan ditampilkan di sini.</p></div></div>
          {emailState === 'error' ? (
            <div className="dashboard-profile-load-error" role="alert">
              <p>{emailError}</p>
              <button type="button" className="dashboard-profile-retry" onClick={() => setEmailLoadAttempt((attempt) => attempt + 1)}>Coba lagi</button>
            </div>
          ) : emailLoading ? (
            <div className="dashboard-profile-loading" role="status">Memuat email...</div>
          ) : emailRecords.length === 0 ? (
            <div className="dashboard-empty-state"><span><Mail size={22} /></span><strong>Belum ada email</strong><p>Email yang kami kirim akan tersedia di sini.</p></div>
          ) : (
            <div className="dashboard-email-layout">
              <div className="dashboard-email-list" role="listbox" aria-label="Daftar email">
                {emailRecords.map((email) => (
                  <button
                    key={email.id}
                    type="button"
                    role="option"
                    aria-selected={email.id === selectedEmailId}
                    className={`dashboard-email-item${email.id === selectedEmailId ? ' is-active' : ''}`}
                    onClick={() => { setSelectedEmailId(email.id); setEmailViewOpen(false) }}
                  >
                    <strong>{email.subject || '(Tanpa subjek)'}</strong>
                    <small>{formatEmailDate(email.created_at)}</small>
                  </button>
                ))}
              </div>
              <div className="dashboard-email-preview">
                {emailDetail.status === 'loading' ? (
                  <div className="dashboard-profile-loading" role="status">Memuat isi email...</div>
                ) : emailDetail.status === 'error' ? (
                  <div className="dashboard-profile-load-error" role="alert"><p>{emailDetail.error}</p></div>
                ) : emailDetail.data ? (
                  <>
                    <div className="dashboard-email-preview-head">
                      <div className="dashboard-email-preview-meta">
                        <h3>{emailDetail.data.subject || '(Tanpa subjek)'}</h3>
                        <p><span>Dari</span> {emailDetail.data.sender || '-'}</p>
                        <p><span>Kepada</span> {emailDetail.data.recipients || '-'}</p>
                        <small>{formatEmailDate(emailDetail.data.created_at)}{emailDetail.data.has_attachment ? ' · Ada lampiran' : ''}</small>
                      </div>
                      <div className="dashboard-email-actions">
                        <button type="button" className="dashboard-email-icon-action" onClick={() => setEmailViewOpen(true)} disabled={emailBusy} aria-label="Lihat email" title="Lihat"><Eye size={15} /></button>
                        <button type="button" className="dashboard-email-icon-action" onClick={() => handleEmailAction('email-resend', selectedEmail || { id: selectedEmailId, subject: emailDetail.data.subject })} disabled={emailBusy} aria-label="Kirim ulang email" title="Kirim ulang"><RefreshCw size={15} /></button>
                        <button type="button" className="dashboard-email-icon-action dashboard-email-icon-danger" onClick={() => setEmailDeleteTarget(selectedEmail || { id: selectedEmailId, subject: emailDetail.data.subject })} disabled={emailBusy} aria-label="Hapus email" title="Hapus"><Trash2 size={15} /></button>
                      </div>
                    </div>
                    {emailDetail.data.content_html ? (
                      <iframe className="dashboard-email-frame" sandbox="allow-same-origin allow-popups" srcDoc={emailDetail.data.content_html} title={emailDetail.data.subject || 'Isi email'} />
                    ) : (
                      <div className="dashboard-email-text"><pre>{emailDetail.data.content_text || 'Tidak ada isi email.'}</pre></div>
                    )}
                  </>
                ) : (
                  <div className="dashboard-empty-state"><span><Mail size={22} /></span><strong>Pilih email</strong><p>Isi email akan tampil di sini.</p></div>
                )}
              </div>
            </div>
          )}
        </section>
      )
    }

    if (activePage === 'wallet') {
      const walletLoading = wallet.status === 'idle' || wallet.status === 'loading'
      return (
        <section className="dashboard-page-panel">
          <div className="dashboard-page-heading"><div><span className="dashboard-section-kicker">PEMBAYARAN</span><h2>Dompet</h2><p>Saldo akun dan aktivitas transaksi.</p></div></div>
          {wallet.status === 'error' ? (
            <div className="dashboard-profile-load-error" role="alert">
              <p>{wallet.error}</p>
              <button type="button" className="dashboard-profile-retry" onClick={() => setWalletLoadAttempt((attempt) => attempt + 1)}>Coba lagi</button>
            </div>
          ) : walletLoading ? (
            <div className="dashboard-profile-loading" role="status">Memuat dompet...</div>
          ) : (
            <>
              <div className="dashboard-wallet-card"><span className="dashboard-stat-icon stat-icon-teal"><Wallet size={19} /></span><span>Saldo akun</span><strong>{formatFullPrice(wallet.balance, wallet.currency)}</strong><small>Saldo tersinkron dengan FossBilling</small><button className="dashboard-primary-action" type="button" onClick={() => { setTopupAmount(''); setTopupMethod(''); setTopupError(''); setTopupOpen(true) }}><CreditCard size={16} /> Tambah saldo</button></div>
              <div className="dashboard-section-heading dashboard-wallet-heading"><div><span className="dashboard-section-kicker">AKTIVITAS</span><h2>Transaksi terbaru</h2></div></div>
              {wallet.transactions.length ? wallet.transactions.map((transaction) => {
                const amount = Number(transaction.amount)
                const credit = Number.isFinite(amount) && amount >= 0
                return (
                  <div className="dashboard-transaction-row" key={transaction.id}>
                    <span className="dashboard-transaction-icon">{credit ? <Wallet size={17} /> : <CreditCard size={17} />}</span>
                    <span><strong>{transaction.description || 'Transaksi saldo'}</strong><small>{formatInvoiceDate(transaction.created_at)}</small></span>
                    <strong className={credit ? 'dashboard-transaction-credit' : 'dashboard-transaction-amount'}>{credit ? '+ ' : '− '}{formatFullPrice(Math.abs(amount), transaction.currency || wallet.currency)}</strong>
                  </div>
                )
              }) : (
                <div className="dashboard-empty-state"><span><Wallet size={22} /></span><strong>Belum ada transaksi</strong><p>Aktivitas saldo akan muncul di sini.</p></div>
              )}
            </>
          )}
        </section>
      )
    }

    if (activePage === 'news') {
      if (newsArticle) {
        const article = newsArticle.article
        const articleDate = article ? formatArticleDate(article.published_at || article.created_at) : ''
        const articleMeta = [articleDate, article?.author ? `oleh ${article.author}` : ''].filter(Boolean).join(' ')
        return (
          <section className="dashboard-page-panel">
            {newsArticle.status !== 'loaded' && (
              <button className="dashboard-text-action dashboard-back-link" type="button" onClick={() => setNewsArticle(null)}>
                <ArrowLeft size={14} /> Kembali ke daftar
              </button>
            )}
            {newsArticle.status === 'loading' && <div className="dashboard-profile-loading" role="status">Memuat berita...</div>}
            {newsArticle.status === 'error' && (
              <div className="dashboard-empty-state">
                <span><Newspaper size={22} /></span>
                <strong>{newsArticle.error}</strong>
                <button className="dashboard-profile-retry" type="button" onClick={() => openNewsArticle(newsArticle.ref || {})}>Coba lagi</button>
              </div>
            )}
            {newsArticle.status === 'loaded' && article && (
              <article className="dashboard-news-article">
                <header className="dashboard-news-article-head">
                  <h2>{article.title}</h2>
                  {articleMeta && <p className="dashboard-news-meta">{articleMeta}</p>}
                  {article.description && <p className="dashboard-news-article-desc">{article.description}</p>}
                </header>
                {article.image && <img className="dashboard-news-image" src={article.image} alt="" />}
                {article.content && (
                  <div className="dashboard-news-article-body" dangerouslySetInnerHTML={{ __html: article.content }} />
                )}
                <footer className="dashboard-news-article-foot">
                  <button className="dashboard-text-action" type="button" onClick={() => setNewsArticle(null)}>
                    <ArrowLeft size={14} /> Kembali ke daftar
                  </button>
                </footer>
              </article>
            )}
          </section>
        )
      }
      return (
        <section className="dashboard-page-panel">
          <div className="dashboard-page-heading"><div><span className="dashboard-section-kicker">PEMBARUAN</span><h2>Berita & pengumuman</h2><p>Informasi terbaru dari Sangatta Cloud.</p></div></div>
          {newsState === 'loading' && <div className="dashboard-profile-loading" role="status">Memuat berita...</div>}
          {newsState === 'error' && (
            <div className="dashboard-empty-state">
              <span><Newspaper size={22} /></span>
              <strong>{newsError}</strong>
              <button className="dashboard-profile-retry" type="button" onClick={() => setNewsLoadAttempt((attempt) => attempt + 1)}>Coba lagi</button>
            </div>
          )}
          {newsState === 'loaded' && (newsItems.length ? (
            <div className="dashboard-news-list">
              {newsItems.map((item) => {
                const date = item.published_at || item.created_at
                return (
                  <article className="dashboard-news-item" key={item.id}>
                    <span className="dashboard-news-icon"><Newspaper size={18} /></span>
                    <div>
                      <span className="dashboard-news-date">{date ? formatInvoiceDate(date) : ''}</span>
                      <h3>{item.title}</h3>
                      {item.description && <p>{item.description}</p>}
                      {item.content && (
                        <button className="dashboard-text-action" type="button" onClick={() => openNewsArticle(item)}>
                          Baca selengkapnya <ArrowRight size={14} />
                        </button>
                      )}
                    </div>
                  </article>
                )
              })}
            </div>
          ) : (
            <div className="dashboard-empty-state"><span><Newspaper size={22} /></span><strong>Belum ada berita</strong><p>Pengumuman terbaru akan muncul di sini.</p></div>
          ))}
        </section>
      )
    }

    if (activePage === 'knowledge-base') {
      const query = articleQuery.trim().toLowerCase()
      const visibleCategories = kbCategories
        .map((category) => {
          const categoryMatch = query !== ''
            && `${category.title} ${category.description ?? ''}`.toLowerCase().includes(query)
          return {
            ...category,
            articles: category.articles.filter((article) =>
              !query || categoryMatch || article.title.toLowerCase().includes(query)),
          }
        })
        .filter((category) => query === ''
          || category.articles.length > 0
          || `${category.title} ${category.description ?? ''}`.toLowerCase().includes(query))
      return (
        <section className="dashboard-page-panel">
          <div className="dashboard-page-heading"><div><span className="dashboard-section-kicker">PANDUAN</span><h2>Pusat bantuan</h2><p>Temukan jawaban untuk pertanyaan seputar akun dan layanan.</p></div></div>
          <label className="dashboard-article-search"><Search size={16} /><input value={articleQuery} onChange={(event) => setArticleQuery(event.target.value)} placeholder="Cari artikel bantuan..." /></label>
          {kbState === 'loading' && <div className="dashboard-profile-loading" role="status">Memuat artikel...</div>}
          {kbState === 'error' && (
            <div className="dashboard-empty-state">
              <span><BookOpen size={22} /></span>
              <strong>{kbError}</strong>
              <button className="dashboard-profile-retry" type="button" onClick={() => setKbLoadAttempt((attempt) => attempt + 1)}>Coba lagi</button>
            </div>
          )}
          {kbState === 'loaded' && (visibleCategories.length ? (
            <div className="dashboard-kb-grid">
              {visibleCategories.map((category) => (
                <article className="dashboard-kb-card" key={category.id}>
                  <div className="dashboard-kb-card-head">
                    <h3>{category.title}</h3>
                    {category.description && <p>{category.description}</p>}
                  </div>
                  <div className="dashboard-kb-card-articles">
                    {category.articles.length ? category.articles.map((article) => (
                      <button className="dashboard-kb-article-link" type="button" key={article.id} onClick={() => openKbArticle(article)}>
                        <BookOpen size={15} />
                        <span>{article.title}</span>
                        <ChevronRight size={15} />
                      </button>
                    )) : <span className="dashboard-kb-card-empty">Belum ada artikel.</span>}
                  </div>
                </article>
              ))}
            </div>
          ) : <div className="dashboard-table-empty">Tidak ada artikel yang cocok dengan pencarianmu.</div>)}
        </section>
      )
    }

    if (activePage === 'storage') {
      return (
        <section className="dashboard-page-panel dashboard-storage-page">
          <div className="dashboard-page-heading">
            <div>
              <span className="dashboard-section-kicker">PENYIMPANAN</span>
              <h2>Storage</h2>
              <p>Akses dan kelola file di penyimpanan pribadimu.</p>
            </div>
          </div>
          {!hasActiveStoragePackage ? (
            <div className="dashboard-empty-state">
              <span><HardDrive size={22} /></span>
              <strong>Tidak ada paket storage aktif</strong>
              <p>Aktifkan paket storage untuk mengakses file manager.</p>
              <button className="dashboard-outline-action" type="button" onClick={() => openPage('orders')}>Lihat produk</button>
            </div>
          ) : storagePage.status === 'loading' && <p className="dashboard-table-empty">Membuka penyimpanan…</p>}
          {!hasActiveStoragePackage ? null : storagePage.status === 'error' && (
            <div className="dashboard-empty-state">
              <span><HardDrive size={22} /></span>
              <strong>{storagePage.error}</strong>
              <button className="dashboard-profile-retry" type="button" onClick={() => setStoragePageRetry((attempt) => attempt + 1)}>Coba lagi</button>
            </div>
          )}
          {hasActiveStoragePackage && storagePage.status === 'loaded' && (
            <iframe className="dashboard-storage-page-frame" src={storagePage.url} title="Storage Area" />
          )}
        </section>
      )
    }

    return null
  }

  if (authState === 'loading') {
    return <main className="auth-loading-screen" role="status"><div className="auth-loading-card"><span className="auth-loading-mark"><Cloud size={26} /></span><span className="auth-card-kicker">AREA PELANGGAN</span><h1>Memeriksa sesi akun</h1><p>Menyiapkan dashboard pribadimu...</p></div></main>
  }

  if (authState === 'error') {
    return <main className="auth-loading-screen"><div className="auth-loading-card"><span className="auth-loading-mark"><ShieldCheck size={26} /></span><span className="auth-card-kicker">AREA PELANGGAN</span><h1>Sesi belum dapat diverifikasi</h1><p>{authError}</p><a className="dashboard-outline-action" href="/login">Kembali ke login</a><button className="dashboard-profile-retry" type="button" onClick={() => window.location.reload()}>Coba lagi</button></div></main>
  }

  return (
    <main className="client-dashboard">
      <aside className={`dashboard-sidebar ${menuOpen ? 'dashboard-sidebar-open' : ''}`}>
        <a className="dashboard-brand" href="/dashboard" onClick={(event) => { event.preventDefault(); openPage('dashboard') }}>
          <span className="dashboard-brand-mark"><img
     src="/images/logo-sc.svg"
     alt=""
     className="h-[34px] w-[34px] object-contain"
   /></span>
          <span>Sangatta <b>Cloud</b><i>.</i></span>
        </a>
        <p className="dashboard-nav-label">MENU UTAMA</p>
        <nav className="dashboard-nav">
          {dashboardMenuItems
            .filter((item) => item.id !== 'storage' || hasActiveStoragePackage)
            .map(({ id, label, icon: Icon }) => (
            <button
              className={`dashboard-nav-link ${activePage === id ? 'dashboard-nav-active' : ''}`}
              type="button"
              aria-current={activePage === id ? 'page' : undefined}
              key={label}
              onClick={() => openPage(id)}
            >
              <Icon size={18} />
              <span>{label}</span>
              {id === 'invoices' && unpaidInvoiceCount > 0 && <span className="dashboard-nav-count">{unpaidInvoiceCount}</span>}
              {id === 'support' && supportUnread > 0 && <span className="dashboard-nav-count">{supportUnread}</span>}
            </button>
          ))}
        </nav>
        <div className="dashboard-sidebar-bottom">
          <div className="dashboard-help-card">
            <span className="dashboard-help-icon"><CircleHelp size={19} /></span>
            <strong>Butuh bantuan?</strong>
            <span>Tim kami siap membantu.</span>
            <button type="button" onClick={() => openPage('support')}>Hubungi dukungan <ArrowRight size={13} /></button>
          </div>
          <a className="dashboard-nav-link" href="/id"><Settings2 size={18} /><span>Beranda website</span></a>
          <p className="dashboard-sidebar-copy">© 2026 Sangatta Cloud</p>
        </div>
      </aside>

      <section className="dashboard-main" id="dashboard">
        <header className="dashboard-topbar">
          <button className="dashboard-menu-toggle" type="button" onClick={() => setMenuOpen((open) => !open)} aria-label={menuOpen ? 'Tutup menu' : 'Buka menu'}>
            {menuOpen ? <X size={20} /> : <Menu size={20} />}
          </button>
          <div
            className="dashboard-search"
            onBlur={(event) => {
              if (!event.currentTarget.contains(event.relatedTarget)) setSearchOpen(false)
            }}
            onKeyDown={(event) => {
              if (event.key === 'Escape') setSearchOpen(false)
            }}
          >
            <Search size={16} />
            <input
              ref={searchInputRef}
              type="search"
              name="dashboard-search"
              aria-label="Cari"
              placeholder="Cari layanan, tagihan..."
              autoComplete="off"
              data-lpignore="true"
              data-1p-ignore="true"
              data-form-type="other"
              value={searchQuery}
              onFocus={() => setSearchOpen(true)}
              onChange={(event) => {
                setSearchQuery(event.target.value)
                setSearchRequested(event.target.value.trim() !== '')
                setSearchOpen(true)
              }}
            />
            {searchQuery !== '' && (
              <button
                type="button"
                className="dashboard-search-clear"
                aria-label="Hapus pencarian"
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => {
                  setSearchQuery('')
                  setSearchRequested(false)
                  setSearchOpen(false)
                  searchInputRef.current?.focus()
                }}
              >
                <X size={14} />
              </button>
            )}
            <kbd>{isMacPlatform ? '⌘ K' : 'Ctrl K'}</kbd>
            {searchOpen && searchQuery.trim() !== '' && (
              <div className="dashboard-search-panel" role="listbox" aria-label="Hasil pencarian">
                {searchResults.services.length === 0 && searchResults.invoices.length === 0 ? (
                  <p>{searchLoading ? 'Memuat hasil...' : `Tidak ada hasil untuk "${searchQuery.trim()}".`}</p>
                ) : (
                  <>
                    {searchResults.services.length > 0 && (
                      <>
                        <p className="dashboard-search-group">Layanan</p>
                        <ul>
                          {searchResults.services.map((order) => (
                            <li key={`service-${order.id}`}>
                              <button type="button" role="option" aria-selected="false" onClick={() => handleSearchServiceSelect(order)}>
                                <strong>{order.title}</strong>
                                <small>Order #{order.id}{order.expires_at ? ` · s/d ${formatInvoiceDate(order.expires_at)}` : ''}</small>
                              </button>
                            </li>
                          ))}
                        </ul>
                      </>
                    )}
                    {searchResults.invoices.length > 0 && (
                      <>
                        <p className="dashboard-search-group">Tagihan</p>
                        <ul>
                          {searchResults.invoices.map((invoice) => (
                            <li key={`invoice-${invoice.id}`}>
                              <button type="button" role="option" aria-selected="false" onClick={() => handleSearchInvoiceSelect(invoice)}>
                                <strong>{invoice.number || `#${invoice.id}`}</strong>
                                <small>{invoice.total === null || invoice.total === undefined ? '-' : formatFullPrice(invoice.total, invoice.currency || 'IDR')} · {invoiceStatusDisplay(invoice.status).label}</small>
                              </button>
                            </li>
                          ))}
                        </ul>
                      </>
                    )}
                  </>
                )}
              </div>
            )}
          </div>
          <div className="dashboard-notification-wrap" onBlur={(event) => {
            if (!event.currentTarget.contains(event.relatedTarget)) setCartOpen(false)
          }} onKeyDown={(event) => {
            if (event.key === 'Escape') setCartOpen(false)
          }}>
            <button className="dashboard-icon-button" type="button" aria-label="Keranjang" aria-haspopup="true" aria-expanded={cartOpen} onClick={() => { setBellOpen(false); setCartOpen((open) => !open) }}>
              <ShoppingCart size={18} />{cart.items.length > 0 && <span className="dashboard-cart-count">{cart.items.length}</span>}
            </button>
            {cartOpen && (
              <div className="dashboard-notification-panel dashboard-cart-panel">
                <div className="dashboard-notification-head"><strong>Keranjang</strong></div>
                {cartError && <p role="alert">{cartError}</p>}
                {cart.items.length === 0 ? <p>Keranjang masih kosong.</p> : (
                  <>
                    <ul>
                      {groupCartItems(cart.items).map((item) => {
                        const categoryId = orderProducts.find((product) => String(product.id) === item.product_id)?.category_id
                        const categoryName = orderCategories.find((category) => category.id === categoryId)?.name
                        return (
                        <li className="dashboard-cart-item" key={item.key}>
                          <span><strong>{categoryName ? `${item.title} - ${categoryName}` : item.title}{item.count > 1 && <em className="dashboard-count" aria-label={`${item.count} item`}>X {item.count}</em>}</strong><small>{periodLabels[item.period] || item.period || '-'} · {formatFullPrice(item.price, cart.currency)}</small></span>
                          <button type="button" aria-label={`Hapus satu ${item.title}`} disabled={isCartBusy} onClick={() => updateCart('cart-remove', { id: item.lastId })}><X size={14} /></button>
                        </li>
                        )
                      })}
                    </ul>
                    <div className="dashboard-cart-total"><span>Total</span><strong>{formatFullPrice(cart.total, cart.currency)}</strong></div>
                    <button className="dashboard-primary-action dashboard-cart-checkout" type="button" onClick={() => openPage('checkout')}>Checkout <ArrowRight size={15} /></button>
                  </>
                )}
              </div>
            )}
          </div>
          <button className="dashboard-topbar-balance" type="button" onClick={() => openPage('wallet')} title="Buka dompet">
            <Wallet size={16} />
            <span className="dashboard-topbar-balance-copy"><small>Saldo akun</small><strong>{wallet.status === 'loaded' ? formatFullPrice(wallet.balance, wallet.currency) : wallet.status === 'error' ? '—' : '…'}</strong></span>
          </button>
          <NotificationBell
            notifications={notifications}
            open={bellOpen}
            onOpenChange={(open) => { if (open) setCartOpen(false); setBellOpen(open) }}
            onSelect={(item) => { markTicketRead(item.ticketId); openPage('support'); setActiveTicketId(String(item.ticketId)) }}
          />
          <div className="dashboard-account-menu-wrap" onBlur={(event) => {
            if (!event.currentTarget.contains(event.relatedTarget)) setAccountMenuOpen(false)
          }} onKeyDown={(event) => {
            if (event.key === 'Escape') setAccountMenuOpen(false)
          }}>
            <button className="dashboard-account" type="button" aria-haspopup="menu" aria-expanded={accountMenuOpen} onClick={() => setAccountMenuOpen((open) => !open)}>
              <span className="dashboard-avatar">{customerInitials}</span>
              <span className="dashboard-account-copy"><strong>{customerName}</strong><small>Akun pelanggan</small></span>
              <ChevronDown size={15} />
            </button>
            {accountMenuOpen && (
              <div className="dashboard-account-menu" role="menu">
                <button type="button" role="menuitem" onClick={() => {
                  setProfileTab('details')
                  setAccountMenuOpen(false)
                  openPage('profile')
                }}><UserRound size={15} /> Profil</button>
                <button type="button" role="menuitem" className="dashboard-account-menu-logout" onClick={handleLogout} disabled={isLoggingOut}><LogOut size={15} /> {isLoggingOut ? 'Keluar...' : 'Keluar'}</button>
              </div>
            )}
          </div>
        </header>

        <div className="dashboard-content">
          {activePage === 'dashboard' ? (
            <>
          <section className="dashboard-welcome">
            <div>
              <span className="dashboard-eyebrow"><Gauge size={14} /> AREA PELANGGAN</span>
              <h1>Selamat datang kembali<span>.</span></h1>
              <p>Ringkasan layanan dan tagihanmu ada di sini.</p>
            </div>
            <button className="dashboard-primary-action" type="button" onClick={() => openPage('orders')}>
              <PackagePlus size={17} /> Pesan layanan
            </button>
          </section>

          <section className="dashboard-stat-grid" aria-label="Ringkasan akun">
            <article
              className="dashboard-stat-card dashboard-stat-card-clickable"
              role="button"
              tabIndex={0}
              onClick={() => openPage('services')}
              onKeyDown={(event) => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); openPage('services') } }}
            >
              <span className="dashboard-stat-icon stat-icon-teal"><Cloud size={19} /></span>
              <span className="dashboard-stat-label">Layanan aktif</span>
              <strong>{serviceState === 'loaded' ? activeServiceOrders.length : '…'}</strong>
              <small><span className="stat-positive">{activeServiceOrders.length > 0 ? 'Semua berjalan' : 'Belum ada layanan'}</span></small>
            </article>
            <article
              className="dashboard-stat-card dashboard-stat-card-clickable"
              role="button"
              tabIndex={0}
              onClick={() => openPage('invoices')}
              onKeyDown={(event) => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); openPage('invoices') } }}
            >
              <span className="dashboard-stat-icon stat-icon-orange"><CreditCard size={19} /></span>
              <span className="dashboard-stat-label">Tagihan Belum Dibayar</span>
              <strong>{invoiceState === 'loaded' ? unpaidInvoiceCount : '…'}</strong>
              <small>{nextUnpaidDueAt ? `Jatuh tempo ${formatInvoiceDate(nextUnpaidDueAt)}` : 'Tidak ada tagihan belum dibayar'}</small>
            </article>
            <article className="dashboard-stat-card">
              <span className="dashboard-stat-icon stat-icon-blue"><HardDrive size={19} /></span>
              <span className="dashboard-stat-label">Penyimpanan terpakai</span>
              {storageUsage.hasUsed || storageUsage.hasQuota ? (
                <>
                  <strong>{storageUsage.hasUsed ? formatStorageBytes(storageUsage.usedBytes) : '—'}</strong>
                  {storageUsage.hasQuota && <div className="dashboard-usage"><span style={{ width: `${storageUsage.pct}%` }} /></div>}
                  <small>{storageUsage.hasQuota ? `${formatStorageBytes(storageUsage.usedBytes)} dari ${formatStorageBytes(storageUsage.quotaBytes)}` : 'Kuota belum diatur'}</small>
                </>
              ) : (
                <>
                  <strong>—</strong>
                  <small>Belum ada data penyimpanan</small>
                </>
              )}
            </article>
          </section>

          <section className="dashboard-section" id="services">
            <div className="dashboard-section-heading">
              <div><span className="dashboard-section-kicker">LAYANANMU</span><h2>Layanan aktif</h2></div>
              <button type="button" onClick={() => openPage('services')}>Lihat semua <ArrowRight size={15} /></button>
            </div>
            <div className="dashboard-services-grid">
              {serviceState === 'loaded' ? (
                activeServiceOrders.length === 0 ? (
                  <p className="dashboard-table-empty">Belum ada layanan aktif.</p>
                ) : activeServiceOrders.slice(0, 4).map((service) => {
                  const currency = typeof service.currency === 'string' && /^[A-Za-z]{3}$/.test(service.currency)
                    ? service.currency.toUpperCase()
                    : 'IDR'
                  const priceValue = service.total ?? service.price
                  const priceLabel = priceValue !== null && priceValue !== undefined && priceValue !== '' && Number.isFinite(Number(priceValue))
                    ? `${formatFullPrice(Number(priceValue), currency)}${servicePeriodLabel(service.period) ? ` / ${servicePeriodLabel(service.period)}` : ''}`
                    : '-'
                  const usedBytes = Number(service.storage?.used_bytes)
                  const quotaBytes = Number(service.storage?.quota_bytes)
                  const hasUsage = Number.isFinite(usedBytes) && quotaBytes > 0
                  const usagePct = hasUsage ? Math.min(100, (usedBytes / quotaBytes) * 100) : 0
                  const usagePctLabel = usagePct > 0 && usagePct < 10
                    ? usagePct.toFixed(usagePct < 1 ? 2 : 1)
                    : String(Math.round(usagePct))
                  // Sliver minimum supaya pemakaian kecil tetap terlihat sebagai bar.
                  const barPct = hasUsage && usedBytes > 0 && usagePct < 1 ? 1 : usagePct
                  return (
                    <article
                      className="dashboard-service-card dashboard-service-card-clickable"
                      key={service.id}
                      role="button"
                      tabIndex={0}
                      onClick={() => openPage('services')}
                      onKeyDown={(event) => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); openPage('services') } }}
                    >
                      <div className="dashboard-service-top">
                        <span className="dashboard-service-icon"><Cloud size={20} /></span>
                        <span className="dashboard-status status-active"><i /> Aktif</span>
                      </div>
                      <h3>{service.title}</h3>
                      <p>{priceLabel}</p>
                      <div className="dashboard-service-usage">
                        <div><span>Perpanjangan</span><strong>{formatInvoiceDate(service.expires_at)}</strong></div>
                        {hasUsage && (
                          <>
                            <div className="dashboard-usage"><span style={{ width: `${barPct}%` }} /></div>
                            <div><span>Penyimpanan</span><strong>{formatStorageBytes(usedBytes)} <small>dari {service.storage.quota || formatStorageBytes(quotaBytes)} · {usagePctLabel}%</small></strong></div>
                          </>
                        )}
                        {!hasUsage && service.storage?.quota && <div><span>Penyimpanan</span><strong>{service.storage.quota}</strong></div>}
                      </div>
                      <div className="dashboard-service-footer">
                        <span>Order <strong>#{service.id}</strong></span>
                        <div className="dashboard-service-actions">
                          {service.storage?.group && <button type="button" onClick={(event) => { event.stopPropagation(); openPage('storage') }}>Storage</button>}
                          <button type="button" onClick={(event) => { event.stopPropagation(); openPage('services') }}>Kelola <ArrowRight size={14} /></button>
                        </div>
                      </div>
                    </article>
                  )
                })
              ) : serviceState === 'error' ? (
                <div className="dashboard-profile-load-error" role="alert">
                  <p>{serviceError}</p>
                  <button type="button" className="dashboard-profile-retry" onClick={() => setServiceLoadAttempt((attempt) => attempt + 1)}>Coba lagi</button>
                </div>
              ) : (
                <p className="dashboard-table-empty">Memuat layanan...</p>
              )}
            </div>
          </section>

          <section className="dashboard-lower-grid">
            <div className="dashboard-panel dashboard-invoices" id="invoices">
              <div className="dashboard-section-heading">
                <div><span className="dashboard-section-kicker">PEMBAYARAN</span><h2>Tagihan terbaru</h2></div>
                <button type="button" onClick={() => openPage('invoices')}>Semua tagihan <ArrowRight size={15} /></button>
              </div>
              <div className="dashboard-table-wrap">
                <table>
                  <thead><tr><th>Nomor</th><th>Tanggal</th><th>Total</th><th>Status</th><th /></tr></thead>
                  <tbody>
                    {invoiceState === 'loaded' ? (
                      invoiceRecords.length === 0 ? (
                        <tr><td className="dashboard-table-empty" colSpan="5">Belum ada tagihan.</td></tr>
                      ) : invoiceRecords.slice(0, 3).map((invoice) => ({
                        id: invoice.number || `#${invoice.id}`,
                        invoiceId: invoice.id,
                        number: invoice.number,
                        date: formatInvoiceDate(invoice.created_at),
                        due: formatInvoiceDate(invoice.due_at),
                        amount: invoice.total === null || invoice.total === undefined
                          ? '-'
                          : formatFullPrice(invoice.total, invoice.currency || 'IDR'),
                        status: invoice.status,
                      })).map((invoice) => (
                        <tr key={invoice.id}>
                          <td><strong>{invoice.id}</strong><small>Jatuh tempo {invoice.due}</small></td>
                          <td>{invoice.date}</td>
                          <td className="invoice-amount">{invoice.amount}</td>
                          <td><span className={`dashboard-status ${invoiceStatusDisplay(invoice.status).tone}`}><i />{invoiceStatusDisplay(invoice.status).label}</span></td>
                          <td><button type="button" className="invoice-download" aria-label={`Unduh ${invoice.id}`} disabled={isPdfDownloading} onClick={() => downloadInvoicePdf(invoice.invoiceId, invoice.number)}><ArrowDownToLine size={16} /></button></td>
                        </tr>
                      ))
                    ) : invoiceState === 'error' ? (
                      <tr><td className="dashboard-table-empty" colSpan="5">
                        {invoiceError}{' '}
                        <button type="button" className="dashboard-profile-retry" onClick={() => setInvoiceLoadAttempt((attempt) => attempt + 1)}>Coba lagi</button>
                      </td></tr>
                    ) : (
                      <tr><td className="dashboard-table-empty" colSpan="5">Memuat tagihan...</td></tr>
                    )}
                  </tbody>
                </table>
              </div>
            </div>

            <aside className="dashboard-side-stack">
              <article className="dashboard-account-card">
                <div className="dashboard-section-heading"><div><span className="dashboard-section-kicker">AKUN</span><h2>Profil singkat</h2></div></div>
                <div className="dashboard-profile">
                  <span className="dashboard-avatar dashboard-avatar-large">{customerInitials}</span>
                  <div><strong>{customerName}</strong><span>{profile?.email || client.email || '—'}</span></div>
                </div>
                <div className="dashboard-profile-meta"><span>ID Pelanggan</span><strong>{client.id ? `#${client.id}` : '—'}</strong></div>
                <div className="dashboard-profile-meta"><span>Mata uang</span><strong>{accountCurrencyLabel}</strong></div>
                <button type="button" className="dashboard-profile-link" onClick={() => openPage('profile')}>Kelola profil <ArrowRight size={14} /></button>
              </article>
              <article className="dashboard-support-card" id="support">
                <span className="dashboard-support-icon"><LifeBuoy size={19} /></span>
                <div><strong>Perlu bantuan?</strong><p>Buat tiket dan tim kami akan segera membantu.</p></div>
                <button type="button" onClick={() => openPage('support')}>Hubungi tim <ArrowRight size={14} /></button>
              </article>
            </aside>
          </section>
            </>
          ) : renderMenuPage()}
          <footer className="dashboard-footer"><span>Ruang digital yang lebih personal.</span><span><FileText size={13} /> Privasi & keamanan adalah prioritas kami.</span></footer>
        </div>
        {emailViewOpen && emailDetail.data && (
          <div className="dashboard-modal-backdrop" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget) setEmailViewOpen(false) }}>
            <div className="dashboard-modal dashboard-modal-wide" role="dialog" aria-modal="true" aria-labelledby="email-view-title" onKeyDown={(event) => { if (event.key === 'Escape') setEmailViewOpen(false) }}>
              <div className="dashboard-modal-header">
                <h3 id="email-view-title">{emailDetail.data.subject || '(Tanpa subjek)'}</h3>
                <button type="button" onClick={() => setEmailViewOpen(false)} aria-label="Tutup"><X size={18} /></button>
              </div>
              <div className="dashboard-modal-body">
                <p className="dashboard-powered-by">
                  Dari {emailDetail.data.sender || '-'} · Kepada {emailDetail.data.recipients || '-'} · {formatEmailDate(emailDetail.data.created_at)}
                </p>
                {emailDetail.data.content_html ? (
                  <iframe className="dashboard-email-frame dashboard-email-frame-large" sandbox="allow-same-origin allow-popups" srcDoc={emailDetail.data.content_html} title={emailDetail.data.subject || 'Isi email'} />
                ) : (
                  <div className="dashboard-email-text"><pre>{emailDetail.data.content_text || 'Tidak ada isi email.'}</pre></div>
                )}
              </div>
            </div>
          </div>
        )}
        {storagePlanOrder && (
          <div className="dashboard-modal-backdrop" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget) closeStoragePlan() }}>
            <div className="dashboard-modal dashboard-modal-wide" role="dialog" aria-modal="true" aria-labelledby="storage-plan-title" onKeyDown={(event) => { if (event.key === 'Escape') closeStoragePlan() }}>
              <div className="dashboard-modal-header">
                <h3 id="storage-plan-title">Ubah Paket — {storagePlanOrder.title}</h3>
                <button type="button" onClick={closeStoragePlan} aria-label="Tutup" disabled={storagePlanBusy}><X size={18} /></button>
              </div>
              <div className="dashboard-modal-body">
                {storagePlanNotice && <p className="dashboard-checkout-error" role="status">{storagePlanNotice}</p>}
                {storageOptions.status === 'loading' && <p className="dashboard-table-empty">Memuat opsi paket…</p>}
                {storageOptions.status === 'error' && <p className="dashboard-table-empty">{storageOptions.error}</p>}
                {storageOptions.status === 'loaded' && !storagePlanOrderRow && (
                  <p className="dashboard-table-empty">Paket ini tidak termasuk produk storage yang dapat diubah.</p>
                )}
                {storagePlanOrderRow && (
                  <>
                    <div className="dashboard-invoice-meta-row">
                      <span>Paket saat ini</span>
                      <strong>{storagePlanOrderRow.title} — {storagePlanOrderRow.quota}</strong>
                    </div>
                    {storagePlanOrderRow.pending_upgrade && (
                      <div className="dashboard-invoice-meta-row">
                        <span>Perubahan paket menunggu pembayaran</span>
                        <strong>
                          Tagihan #{storagePlanOrderRow.pending_upgrade.invoice_id}
                          {' · '}
                          <button type="button" className="dashboard-text-action" disabled={isCheckingInvoicePayment} onClick={() => openInvoicePayById(storagePlanOrderRow.pending_upgrade.invoice_id)}>Bayar</button>
                          {' · '}
                          <button type="button" className="dashboard-text-action" disabled={storagePlanBusy} onClick={() => handleStorageChangeCancel('upgrade')}>Batalkan</button>
                        </strong>
                      </div>
                    )}
                    {storagePlanOrderRow.pending_downgrade && (
                      <div className="dashboard-invoice-meta-row">
                        <span>Downgrade terjadwal</span>
                        <strong>
                          Berlaku {storagePlanOrderRow.pending_downgrade.effective_at
                            ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric' }).format(new Date(String(storagePlanOrderRow.pending_downgrade.effective_at).replace(' ', 'T')))
                            : '-'}
                          {' · '}
                          <button type="button" className="dashboard-text-action" disabled={storagePlanBusy} onClick={() => handleStorageChangeCancel('downgrade')}>Batalkan</button>
                        </strong>
                      </div>
                    )}
                    <div className="dashboard-checkout-items dashboard-storage-plan-options" style={{ listStyle: 'none', padding: 0, margin: '12px 0' }}>
                      {storagePlanOrderRow.options.length === 0 && (
                        <li><span>Tidak ada paket lain yang tersedia.</span></li>
                      )}
                      {storagePlanOrderRow.options.map((option) => (
                        <li key={option.product_id} className="dashboard-storage-plan-option">
                          <div className="dashboard-storage-plan-option-head">
                            <strong>{option.direction === 'upgrade' ? 'Upgrade' : 'Downgrade'} ke {option.title}</strong>
                            <small>{option.quota}</small>
                          </div>
                          <div className="dashboard-storage-plan-choices">
                            <button type="button" disabled={storagePlanBusy || Boolean(storagePlanOrderRow.pending_upgrade)} onClick={() => handleStorageChange(option)}>
                              <span>{option.direction === 'upgrade' ? 'Upgrade' : 'Downgrade'}</span>
                              <small>{option.period_price != null ? formatFullPrice(Number(option.period_price), 'IDR') : ''}</small>
                            </button>
                          </div>
                        </li>
                      ))}
                    </div>
                    {storagePlanOrderRow.pending_upgrade && (
                      <p className="dashboard-table-empty">Selesaikan atau batalkan tagihan perubahan paket yang menunggu sebelum mengubah paket lagi.</p>
                    )}
                  </>
                )}
              </div>
            </div>
          </div>
        )}
        {renewTarget && (
          <div className="dashboard-modal-backdrop" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget) closeRenew() }}>
            <div className="dashboard-modal" role="dialog" aria-modal="true" aria-labelledby="renew-title" onKeyDown={(event) => { if (event.key === 'Escape') closeRenew() }}>
              <div className="dashboard-modal-header">
                <h3 id="renew-title">Perpanjang — {renewTarget.title}</h3>
                <button type="button" onClick={closeRenew} aria-label="Tutup" disabled={renewBusy}><X size={18} /></button>
              </div>
              <div className="dashboard-modal-body">
                {renewNotice && <p className="dashboard-checkout-error" role="status">{renewNotice}</p>}
                {renewData.status === 'loading' && <p className="dashboard-table-empty">Memuat opsi perpanjangan…</p>}
                {renewData.status === 'error' && <p className="dashboard-table-empty">{renewData.error}</p>}
                {renewData.status === 'loaded' && renewData.data && (
                  <>
                    {renewData.data.pending && (
                      <div className="dashboard-invoice-meta-row">
                        <span>Perpanjangan menunggu pembayaran</span>
                        <strong>
                          Tagihan #{renewData.data.pending.invoice_id}
                          {' · '}
                          <button type="button" className="dashboard-text-action" disabled={isCheckingInvoicePayment} onClick={() => openInvoicePayById(renewData.data.pending.invoice_id)}>Bayar</button>
                          {' · '}
                          <button type="button" className="dashboard-text-action" disabled={renewBusy} onClick={handleRenewCancel}>Batalkan</button>
                        </strong>
                      </div>
                    )}
                    <div className="dashboard-checkout-items dashboard-storage-plan-options" style={{ listStyle: 'none', padding: 0, margin: '12px 0' }}>
                      {renewData.data.options.map((option) => (
                        <li key={option.months}>
                          <button
                            type="button"
                            className="dashboard-outline-action"
                            style={{ width: '100%', justifyContent: 'space-between' }}
                            disabled={renewBusy || Boolean(renewData.data.pending)}
                            onClick={() => setRenewMonths(option.months)}
                          >
                            <span>{option.months} bulan</span>
                            <span>{formatFullPrice(option.price, 'IDR')}</span>
                          </button>
                        </li>
                      ))}
                    </div>
                    {renewMonths && (() => {
                      const selected = renewData.data.options.find((option) => option.months === renewMonths)
                      return selected ? (
                        <div className="dashboard-invoice-meta-row">
                          <span>Total perpanjangan {selected.months} bulan</span>
                          <strong>{formatFullPrice(selected.price, 'IDR')}</strong>
                        </div>
                      ) : null
                    })()}
                    <div className="dashboard-modal-actions">
                      <button type="button" className="dashboard-outline-action" onClick={closeRenew} disabled={renewBusy}>Tutup</button>
                      <button type="button" className="dashboard-primary-action" onClick={handleRenewPay} disabled={renewBusy || !renewMonths || Boolean(renewData.data.pending)}>
                        {renewBusy ? 'Memproses…' : 'Bayar'}
                      </button>
                    </div>
                  </>
                )}
              </div>
            </div>
          </div>
        )}
        {emailDeleteTarget && (
          <div className="dashboard-modal-backdrop" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget && !isEmailDeleting) setEmailDeleteTarget(null) }}>
            <div className="dashboard-modal" role="dialog" aria-modal="true" aria-labelledby="email-delete-title" onKeyDown={(event) => { if (event.key === 'Escape' && !isEmailDeleting) setEmailDeleteTarget(null) }}>
              <h3 id="email-delete-title">Hapus email?</h3>
              <p>Email "{emailDeleteTarget.subject || '(Tanpa subjek)'}" akan dihapus dari riwayat dan tidak dapat dikembalikan.</p>
              <div className="dashboard-modal-actions">
                <button className="dashboard-outline-action" type="button" disabled={isEmailDeleting} onClick={() => setEmailDeleteTarget(null)}>Batal</button>
                <button className="dashboard-danger-action" type="button" disabled={isEmailDeleting || emailBusyId !== ''} onClick={() => { setIsEmailDeleting(true); handleEmailAction('email-delete', emailDeleteTarget).finally(() => setIsEmailDeleting(false)) }}>{isEmailDeleting ? 'Menghapus...' : 'Ya, hapus'}</button>
              </div>
            </div>
          </div>
        )}
        {periodConflict && (
          <div className="dashboard-modal-backdrop" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget) setPeriodConflict(null) }}>
            <div className="dashboard-modal" role="dialog" aria-modal="true" aria-labelledby="period-conflict-title">
              <h3 id="period-conflict-title">Ganti durasi produk?</h3>
              <p>
                <strong>{periodConflict.title}</strong> sudah ada di keranjang dengan durasi{' '}
                <strong>{periodLabels[periodConflict.existing_period] || periodConflict.existing_period}</strong>.
                Produk itu akan dihapus dan digantikan dengan durasi{' '}
                <strong>{periodLabels[periodConflict.new_period] || periodConflict.new_period}</strong>.
              </p>
              <div className="dashboard-modal-actions">
                <button className="dashboard-outline-action" type="button" disabled={isCartBusy} onClick={() => setPeriodConflict(null)}>Batal</button>
                <button className="dashboard-primary-action" type="button" disabled={isCartBusy} onClick={handleReplacePeriod}>{isCartBusy ? 'Mengganti...' : 'Ya, ganti durasi'}</button>
              </div>
            </div>
          </div>
        )}
        {kbArticleModal.article && (
          <div className="dashboard-modal-backdrop" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget) setKbArticleModal({ status: 'idle', article: null, error: '' }) }}>
            <div className="dashboard-modal dashboard-modal-wide" role="dialog" aria-modal="true" aria-labelledby="kb-article-title" onKeyDown={(event) => { if (event.key === 'Escape') setKbArticleModal({ status: 'idle', article: null, error: '' }) }}>
              <div className="dashboard-modal-header">
                <h3 id="kb-article-title">Pusat Bantuan</h3>
                <button type="button" onClick={() => setKbArticleModal({ status: 'idle', article: null, error: '' })} aria-label="Tutup"><X size={18} /></button>
              </div>
              <div className="dashboard-modal-body">
                {kbArticleModal.status === 'loading' && <div className="dashboard-profile-loading" role="status">Memuat artikel...</div>}
                {kbArticleModal.status === 'error' && (
                  <div className="dashboard-empty-state">
                    <span><BookOpen size={22} /></span>
                    <strong>{kbArticleModal.error}</strong>
                    <button className="dashboard-profile-retry" type="button" onClick={() => openKbArticle(kbArticleModal.article)}>Coba lagi</button>
                  </div>
                )}
                {kbArticleModal.status === 'loaded' && (
                  <article className="dashboard-kb-article">
                    {kbArticleModal.article.category?.title && (
                      <span className="dashboard-kb-category">{kbArticleModal.article.category.title}</span>
                    )}
                    <h1 className="dashboard-kb-title">{kbArticleModal.article.title}</h1>
                    {kbArticleHtml ? (
                      <div className="dashboard-kb-content" dangerouslySetInnerHTML={{ __html: kbArticleHtml }} />
                    ) : (
                      <p className="dashboard-kb-content">Artikel ini belum memiliki konten.</p>
                    )}
                  </article>
                )}
              </div>
            </div>
          </div>
        )}
        {ticketModalOpen && (
          <div className="dashboard-modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) { setTicketRelOrder(null); setTicketModalOpen(false) } }}>
            <form
              className="dashboard-modal"
              role="dialog"
              aria-modal="true"
              aria-labelledby="ticket-modal-title"
              onKeyDown={(event) => { if (event.key === 'Escape') { setTicketRelOrder(null); setTicketModalOpen(false) } }}
              onSubmit={handleTicketCreate}
            >
              <div className="dashboard-modal-header">
                <h3 id="ticket-modal-title">Buat tiket baru</h3>
                <button type="button" onClick={() => { setTicketRelOrder(null); setTicketModalOpen(false) }} aria-label="Tutup"><X size={18} /></button>
              </div>
              <div className="dashboard-modal-body">
                {ticketRelOrder && (
                  <p className="dashboard-ticket-rel-note">Tiket akan terhubung ke order <strong>#{ticketRelOrder.id} — {ticketRelOrder.title}</strong>.</p>
                )}
                <label className="dashboard-profile-field"><span>Helpdesk</span><select name="support_helpdesk_id" disabled={helpdeskState === 'loading'}>
                  {helpdeskState === 'loading' && <option>Memuat...</option>}
                  {helpdeskState === 'error' && <option value="">Helpdesk tidak dapat dimuat</option>}
                  {helpdesks.map((helpdesk) => <option key={helpdesk.value} value={helpdesk.value}>{helpdesk.label}</option>)}
                </select></label>
                <label className="dashboard-profile-field"><span>Subjek <b>*</b></span><input name="subject" type="text" required autoFocus defaultValue={ticketRelOrder ? `Order #${ticketRelOrder.id} — ${ticketRelOrder.title}` : ''} /></label>
                <label className="dashboard-profile-field"><span>Pesan <b>*</b></span><textarea name="message" rows={6} required /></label>
              </div>
              <div className="dashboard-modal-footer">
                <button className="dashboard-primary-action" type="submit" disabled={isCreatingTicket || helpdeskState !== 'loaded'}>{isCreatingTicket ? 'Mengirim...' : 'Kirim'}</button>
              </div>
            </form>
          </div>
        )}
        {invoicePayModal && (
          <div
            className="dashboard-modal-backdrop"
            role="presentation"
            onMouseDown={(event) => { if (event.target === event.currentTarget && !isPayingInvoice) { setInvoicePayModal(null); setBalancePayOpen(false); setInvoicePayMethod(''); setInvoicePayError('') } }}
          >
            <div className="dashboard-modal" role="dialog" aria-modal="true" aria-labelledby="invoice-pay-modal-title" onKeyDown={(event) => { if (event.key === 'Escape' && !isPayingInvoice) { setInvoicePayModal(null); setBalancePayOpen(false); setInvoicePayMethod(''); setInvoicePayError('') } }}>
              <div className="dashboard-modal-header">
                <h3 id="invoice-pay-modal-title">Bayar tagihan {invoicePayModal.number || `#${invoicePayModal.id}`}</h3>
                <button type="button" onClick={() => { if (!isPayingInvoice) { setInvoicePayModal(null); setBalancePayOpen(false); setInvoicePayMethod(''); setInvoicePayError('') } }} aria-label="Tutup" disabled={isPayingInvoice}><X size={18} /></button>
              </div>
              <div className="dashboard-modal-body">
                <p className="dashboard-powered-by">
                  Total: <strong>{invoicePayModal.total === null || invoicePayModal.total === undefined ? '-' : formatFullPrice(invoicePayModal.total, invoicePayModal.currency || 'IDR')}</strong>
                  {invoicePayModal.due_at ? ` · Jatuh tempo ${formatInvoiceDate(invoicePayModal.due_at)}` : ''}
                </p>
                {paymentMethods.status === 'loading' && <p className="dashboard-powered-by">Memuat metode pembayaran...</p>}
                {paymentMethods.status === 'error' && <p className="dashboard-checkout-error" role="alert">{paymentMethods.error}</p>}
                {paymentMethods.status === 'ready' && (() => {
                  const methodId = (method) => `${method.payment_type}:${method.bank_code || ''}`
                  const vaMethods = paymentMethods.items.filter((method) => method.payment_type === 'va' && method.bank_code !== 'BJB' && method.bank_code !== 'SMBC' && method.bank_code !== 'DBS')
                  return (
                    <>
                      {vaMethods.length > 0 && (
                        <>
                          <p className="dashboard-payment-group">Virtual Account</p>
                          <div className="dashboard-bank-grid" role="radiogroup" aria-label="Virtual Account">
                            {vaMethods.map((method) => (
                              <button type="button" role="radio" aria-checked={invoicePayMethod === methodId(method)} aria-label={`Virtual Account ${method.display_name}`} title={method.display_name} className={`dashboard-bank-option${invoicePayMethod === methodId(method) ? ' is-active' : ''}`} key={methodId(method)} onClick={() => { setInvoicePayMethod(methodId(method)); setInvoicePayError('') }}>
                                {typeof method.logo_url === 'string' && method.logo_url.startsWith('https://')
                                  ? <img src={method.logo_url} alt="" loading="lazy" />
                                  : <span>{method.bank_code}</span>}
                              </button>
                            ))}
                            <button type="button" role="radio" aria-checked={invoicePayMethod === 'qris:'} aria-label="QRIS" title="QRIS" className={`dashboard-bank-option dashboard-bank-qris${invoicePayMethod === 'qris:' ? ' is-active' : ''}`} onClick={() => { setInvoicePayMethod('qris:'); setInvoicePayError('') }}>
                              <img src={QRIS_LOGO_URL} alt="" loading="lazy" referrerPolicy="no-referrer" />
                              <span>QRIS</span>
                            </button>
                            <button type="button" className="dashboard-bank-option dashboard-bank-balance" aria-label="Bayar dengan saldo" title="Bayar dengan saldo" onClick={() => { setBalancePayError(''); setBalancePayOpen(true) }}>
                              <Wallet size={22} />
                              <span>Saldo</span>
                            </button>
                          </div>
                          <p className="dashboard-fee-note">* Biaya transaksi virtual account Rp 4.440,-</p>
                          <p className="dashboard-fee-note">* QRIS dikenai biaya transaksi MDR 0,29% (+0,7% untuk nominal di atas Rp 100.000); nominal akhir mendapat kode unik.</p>
                        </>
                      )}
                    </>
                  )
                })()}
                {invoicePayError && <p className="dashboard-checkout-error" role="alert">{invoicePayError}</p>}
              </div>
              <div className="dashboard-modal-footer">
                <button className="dashboard-outline-action" type="button" disabled={isPayingInvoice} onClick={() => { setInvoicePayModal(null); setBalancePayOpen(false); setInvoicePayMethod(''); setInvoicePayError('') }}>Batal</button>
                <button className="dashboard-primary-action" type="button" disabled={isPayingInvoice || isBalancePayBusy || !invoicePayMethod || paymentMethods.status !== 'ready'} onClick={handlePayInvoice}>
                  {isPayingInvoice ? 'Memproses...' : <><CreditCard size={15} /> Bayar sekarang</>}
                </button>
              </div>
            </div>
          </div>
        )}
        {balancePayOpen && invoicePayModal && (
          <div
            className="dashboard-modal-backdrop"
            role="presentation"
            onMouseDown={(event) => { if (event.target === event.currentTarget && !isBalancePayBusy) { setBalancePayOpen(false); setBalancePayError('') } }}
          >
            <div className="dashboard-modal" role="dialog" aria-modal="true" aria-labelledby="balance-pay-modal-title" onKeyDown={(event) => { if (event.key === 'Escape' && !isBalancePayBusy) { setBalancePayOpen(false); setBalancePayError('') } }}>
              <div className="dashboard-modal-header">
                <h3 id="balance-pay-modal-title">Bayar dengan saldo</h3>
                <button type="button" onClick={() => { if (!isBalancePayBusy) { setBalancePayOpen(false); setBalancePayError('') } }} aria-label="Tutup" disabled={isBalancePayBusy}><X size={18} /></button>
              </div>
              <div className="dashboard-modal-body">
                <p className="dashboard-powered-by">
                  Tagihan {invoicePayModal.number || `#${invoicePayModal.id}`}: <strong style={{ fontSize: '1.35rem' }}>{invoicePayModal.total === null || invoicePayModal.total === undefined ? '-' : formatFullPrice(invoicePayModal.total, invoicePayModal.currency || 'IDR')}</strong>
                </p>
                <p className="dashboard-powered-by">
                  Saldo tersedia: <strong>{wallet.status === 'loaded' ? formatFullPrice(wallet.balance, wallet.currency) : 'Memuat…'}</strong>
                </p>
                {balancePayError && <p className="dashboard-checkout-error" role="alert">{balancePayError}</p>}
              </div>
              <div className="dashboard-modal-footer">
                <button className="dashboard-outline-action" type="button" disabled={isBalancePayBusy} onClick={() => { setBalancePayOpen(false); setBalancePayError('') }}>Batal</button>
                <button className="dashboard-primary-action" type="button" disabled={isBalancePayBusy || wallet.status !== 'loaded'} onClick={handlePayWithBalance}>
                  {isBalancePayBusy ? 'Memproses...' : <><Wallet size={15} /> Bayar dengan saldo</>}
                </button>
              </div>
            </div>
          </div>
        )}
        {checkoutBalanceOpen && (
          <div
            className="dashboard-modal-backdrop"
            role="presentation"
            onMouseDown={(event) => { if (event.target === event.currentTarget && !isCheckoutBalanceBusy) { setCheckoutBalanceOpen(false); setCheckoutBalanceError('') } }}
          >
            <div className="dashboard-modal" role="dialog" aria-modal="true" aria-labelledby="checkout-balance-modal-title" onKeyDown={(event) => { if (event.key === 'Escape' && !isCheckoutBalanceBusy) { setCheckoutBalanceOpen(false); setCheckoutBalanceError('') } }}>
              <div className="dashboard-modal-header">
                <h3 id="checkout-balance-modal-title">Bayar dengan saldo</h3>
                <button type="button" onClick={() => { if (!isCheckoutBalanceBusy) { setCheckoutBalanceOpen(false); setCheckoutBalanceError('') } }} aria-label="Tutup" disabled={isCheckoutBalanceBusy}><X size={18} /></button>
              </div>
              <div className="dashboard-modal-body">
                <p className="dashboard-powered-by">
                  Total pembayaran: <strong style={{ fontSize: '1.35rem' }}>{formatFullPrice(cart.total, cart.currency)}</strong>
                </p>
                <p className="dashboard-powered-by">
                  Saldo tersedia: <strong>{wallet.status === 'loaded' ? formatFullPrice(wallet.balance, wallet.currency) : 'Memuat…'}</strong>
                </p>
                <input
                  className="dashboard-autofill-username"
                  type="email"
                  name="username"
                  autoComplete="username"
                  value={accountEmail}
                  readOnly
                  tabIndex={-1}
                  aria-hidden="true"
                />
                <label className="dashboard-profile-field dashboard-profile-field-wide">
                  <span>Password akun <b>*</b></span>
                  <input
                    id="checkout-balance-password"
                    name="password"
                    type="password"
                    autoComplete="current-password"
                    placeholder="Konfirmasi password"
                    value={checkoutBalancePassword}
                    onChange={(event) => { setCheckoutBalancePassword(event.target.value); setCheckoutBalanceError('') }}
                  />
                </label>
                {checkoutBalanceError && <p className="dashboard-checkout-error" role="alert">{checkoutBalanceError}</p>}
              </div>
              <div className="dashboard-modal-footer">
                <button className="dashboard-outline-action" type="button" disabled={isCheckoutBalanceBusy} onClick={() => { setCheckoutBalanceOpen(false); setCheckoutBalanceError('') }}>Batal</button>
                <button className="dashboard-primary-action" type="button" disabled={isCheckoutBalanceBusy || !checkoutBalancePassword || wallet.status !== 'loaded' || cart.items.length === 0} onClick={handleCheckoutBalance}>
                  {isCheckoutBalanceBusy ? 'Memproses...' : <><Wallet size={15} /> Bayar dengan saldo</>}
                </button>
              </div>
            </div>
          </div>
        )}
        {topupOpen && (
          <div
            className="dashboard-modal-backdrop"
            role="presentation"
            onMouseDown={(event) => { if (event.target === event.currentTarget && !isTopupBusy) { setTopupOpen(false); setTopupError('') } }}
          >
            <div className="dashboard-modal" role="dialog" aria-modal="true" aria-labelledby="topup-modal-title" onKeyDown={(event) => { if (event.key === 'Escape' && !isTopupBusy) { setTopupOpen(false); setTopupError('') } }}>
              <div className="dashboard-modal-header">
                <h3 id="topup-modal-title">Tambah saldo</h3>
                <button type="button" onClick={() => { if (!isTopupBusy) { setTopupOpen(false); setTopupError('') } }} aria-label="Tutup" disabled={isTopupBusy}><X size={18} /></button>
              </div>
              <div className="dashboard-modal-body">
                <label className="dashboard-profile-field dashboard-profile-field-wide">
                  <span>Nominal <b>*</b></span>
                  <input
                    type="text"
                    inputMode="numeric"
                    placeholder="contoh: 50000"
                    value={topupAmount}
                    onChange={(event) => { setTopupAmount(event.target.value.replace(/[^0-9]/g, '')); setTopupError('') }}
                    maxLength={12}
                  />
                  <small>Minimal Rp 10.000, maksimal Rp 100.000.000 per transaksi.</small>
                </label>
                {Number(topupAmount) > 0 && <p className="dashboard-powered-by">Total: <strong>{formatFullPrice(Number(topupAmount), 'IDR')}</strong></p>}
                {paymentMethods.status === 'loading' && <p className="dashboard-powered-by">Memuat metode pembayaran...</p>}
                {paymentMethods.status === 'error' && <p className="dashboard-checkout-error" role="alert">{paymentMethods.error}</p>}
                {paymentMethods.status === 'ready' && (() => {
                  const methodId = (method) => `${method.payment_type}:${method.bank_code || ''}`
                  const vaMethods = paymentMethods.items.filter((method) => method.payment_type === 'va' && method.bank_code !== 'BJB' && method.bank_code !== 'SMBC' && method.bank_code !== 'DBS')
                  return (
                    <>
                      {vaMethods.length > 0 && (
                        <>
                          <p className="dashboard-payment-group">Virtual Account</p>
                          <div className="dashboard-bank-grid" role="radiogroup" aria-label="Virtual Account">
                            {vaMethods.map((method) => (
                              <button type="button" role="radio" aria-checked={topupMethod === methodId(method)} aria-label={`Virtual Account ${method.display_name}`} title={method.display_name} className={`dashboard-bank-option${topupMethod === methodId(method) ? ' is-active' : ''}`} key={methodId(method)} onClick={() => { setTopupMethod(methodId(method)); setTopupError('') }}>
                                {typeof method.logo_url === 'string' && method.logo_url.startsWith('https://')
                                  ? <img src={method.logo_url} alt="" loading="lazy" />
                                  : <span>{method.bank_code}</span>}
                              </button>
                            ))}
                            <button type="button" role="radio" aria-checked={topupMethod === 'qris:'} aria-label="QRIS" title="QRIS" className={`dashboard-bank-option dashboard-bank-qris${topupMethod === 'qris:' ? ' is-active' : ''}`} onClick={() => { setTopupMethod('qris:'); setTopupError('') }}>
                              <img src={QRIS_LOGO_URL} alt="" loading="lazy" referrerPolicy="no-referrer" />
                              <span>QRIS</span>
                            </button>
                          </div>
                          <p className="dashboard-fee-note">* Biaya transaksi virtual account Rp 4.440,-</p>
                          <p className="dashboard-fee-note">* QRIS dikenai biaya transaksi MDR 0,29% (+0,7% untuk nominal di atas Rp 100.000); nominal akhir mendapat kode unik.</p>
                        </>
                      )}
                    </>
                  )
                })()}
                {topupError && <p className="dashboard-checkout-error" role="alert">{topupError}</p>}
              </div>
              <div className="dashboard-modal-footer">
                <button className="dashboard-outline-action" type="button" disabled={isTopupBusy} onClick={() => { setTopupOpen(false); setTopupError('') }}>Batal</button>
                <button className="dashboard-primary-action" type="button" disabled={isTopupBusy || !topupMethod || paymentMethods.status !== 'ready' || Number(topupAmount) < 10000} onClick={handleTopup}>
                  {isTopupBusy ? 'Memproses...' : <><CreditCard size={15} /> Lanjut bayar</>}
                </button>
              </div>
            </div>
          </div>
        )}
        {notice && (
          <div className="dashboard-toast" role="status">
            <span>{notice}</span>
            <button type="button" onClick={() => setNotice('')} aria-label="Tutup"><X size={15} /></button>
          </div>
        )}
      </section>
    </main>
  )
}

export default ClientDashboardPage
