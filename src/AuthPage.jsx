import { useEffect, useRef, useState } from 'react'
import {
  ArrowLeft,
  ArrowRight,
  Check,
  Cloud,
  Eye,
  EyeOff,
  LockKeyhole,
  LoaderCircle,
  Mail,
  ShieldCheck,
  Sparkles,
} from 'lucide-react'

function GoogleMark() {
  return <span className="google-mark" aria-hidden="true">G</span>
}

function friendlyAuthError(message) {
  const normalized = message.trim().toLowerCase()

  if (/email.*(already|exist|registered|taken)|(already|exist|registered|taken).*email/.test(normalized)) {
    return 'Email ini sudah terdaftar. Coba masuk atau gunakan alamat email lain.'
  }
  if (/please check your login details|check.*(login details|credentials)/.test(normalized)) {
    return 'Email atau kata sandi tidak sesuai. Periksa kembali lalu coba lagi.'
  }
  if (/invalid.*(email|password)|(email|password).*(invalid|incorrect|wrong)|credentials/.test(normalized)) {
    return 'Email atau kata sandi tidak sesuai. Periksa kembali lalu coba lagi.'
  }
  if (/csrf|session expired|sesi kedaluwarsa/.test(normalized)) {
    return 'Sesi formulir sudah kedaluwarsa. Muat ulang halaman lalu coba lagi.'
  }
  if (/password.*(confirm|match)|confirm.*password/.test(normalized)) {
    return 'Konfirmasi kata sandi belum sesuai.'
  }
  if (/email/.test(normalized) && /(valid|format|required|empty)/.test(normalized)) {
    return 'Masukkan alamat email yang valid.'
  }
  if (/networkerror|failed to fetch|fetch failed/.test(normalized)) {
    return 'Tidak dapat terhubung ke layanan akun. Periksa koneksi internet lalu coba lagi.'
  }

  return message || 'Layanan akun sedang tidak tersedia. Coba lagi nanti.'
}

const phoneCountryCodes = [
  ['62', 'Indonesia (+62)'],
  ['60', 'Malaysia (+60)'],
  ['65', 'Singapura (+65)'],
  ['66', 'Thailand (+66)'],
  ['84', 'Vietnam (+84)'],
  ['63', 'Filipina (+63)'],
  ['81', 'Jepang (+81)'],
  ['82', 'Korea Selatan (+82)'],
  ['852', 'Hong Kong (+852)'],
  ['86', 'Tiongkok (+86)'],
  ['91', 'India (+91)'],
  ['61', 'Australia (+61)'],
  ['64', 'Selandia Baru (+64)'],
  ['1', 'AS / Kanada (+1)'],
  ['44', 'Inggris (+44)'],
  ['49', 'Jerman (+49)'],
  ['33', 'Prancis (+33)'],
  ['39', 'Italia (+39)'],
  ['34', 'Spanyol (+34)'],
  ['31', 'Belanda (+31)'],
  ['32', 'Belgia (+32)'],
  ['43', 'Austria (+43)'],
  ['41', 'Swiss (+41)'],
  ['46', 'Swedia (+46)'],
  ['47', 'Norwegia (+47)'],
  ['45', 'Denmark (+45)'],
  ['358', 'Finlandia (+358)'],
  ['48', 'Polandia (+48)'],
  ['351', 'Portugal (+351)'],
  ['30', 'Yunani (+30)'],
  ['90', 'Turki (+90)'],
  ['971', 'UEA (+971)'],
  ['966', 'Arab Saudi (+966)'],
  ['55', 'Brasil (+55)'],
  ['52', 'Meksiko (+52)'],
  ['54', 'Argentina (+54)'],
  ['56', 'Chili (+56)'],
  ['57', 'Kolombia (+57)'],
  ['51', 'Peru (+51)'],
]

const nextParam = () => new URLSearchParams(window.location.search).get('next')
const wantsStorage = () => nextParam() === 'storage'
const postLoginTarget = () => {
  const next = nextParam()
  if (next && next.startsWith('/') && !next.startsWith('//')) return next
  return '/dashboard'
}

async function openStorageArea(csrfToken) {
  const response = await fetch('/api/fossbilling-auth.php?action=storage-url', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
    body: '{}',
  })
  const result = await response.json().catch(() => null)
  if (!response.ok || typeof result?.url !== 'string') {
    throw new Error(result?.error || 'Storage Area tidak dapat dibuka.')
  }
  window.location.assign(result.url)
}

function AuthPage({ mode = 'login' }) {
  const isSignup = mode === 'signup'
  const [showPassword, setShowPassword] = useState(false)
  const [notice, setNotice] = useState('')
  const [noticeType, setNoticeType] = useState('error')
  const [csrfToken, setCsrfToken] = useState('')
  const [isSubmitting, setIsSubmitting] = useState(false)
  const [isRedirecting, setIsRedirecting] = useState(false)
  const [googleAuth, setGoogleAuth] = useState(null)
  const [googlePending, setGooglePending] = useState(false)
  const [isConfirmingGoogle, setIsConfirmingGoogle] = useState(false)

  useEffect(() => {
    if (!isRedirecting) return undefined

    if (wantsStorage()) return undefined

    const timeout = window.setTimeout(() => window.location.assign(isSignup ? '/dashboard' : postLoginTarget()), 1400)
    return () => window.clearTimeout(timeout)
  }, [isRedirecting, isSignup])

  useEffect(() => {
    if (new URLSearchParams(window.location.search).get('google_error') === '1') {
      setNoticeType('error')
      setNotice('Login dengan Google gagal atau dibatalkan. Silakan coba lagi.')
    }
  }, [])

  const isRedirectingRef = useRef(isRedirecting)
  useEffect(() => {
    isRedirectingRef.current = isRedirecting
  }, [isRedirecting])

  useEffect(() => {
    const onPageShow = (event) => {
      if (event.persisted && isRedirectingRef.current) {
        window.location.reload()
      }
    }
    window.addEventListener('pageshow', onPageShow)
    return () => window.removeEventListener('pageshow', onPageShow)
  }, [])

  useEffect(() => {
    const controller = new AbortController()

    fetch('/api/fossbilling-auth.php?action=status', { signal: controller.signal })
      .then(async (response) => {
        const result = await response.json()
        if (!response.ok || typeof result.csrfToken !== 'string') {
          throw new Error(result.error || 'Sesi tidak dapat disiapkan. Muat ulang halaman.')
        }
        setCsrfToken(result.csrfToken)
        setGoogleAuth(result.googleAuth || null)
        setGooglePending(result.googleBridgePending === true)
        if (result.googleBridgePending === true) {
          setNoticeType('success')
          setNotice('Login dengan Google berhasil. Klik "Selesaikan login dengan Google" untuk masuk dashboard.')
        }
        if (result.authenticated === true) {
          setIsRedirecting(true)
          if (wantsStorage()) {
            await openStorageArea(result.csrfToken)
          }
        }
      })
      .catch((error) => {
        if (error.name !== 'AbortError') {
          setIsRedirecting(false)
          setNotice(error.message || 'Sesi tidak dapat disiapkan. Muat ulang halaman.')
        }
      })

    return () => controller.abort()
  }, [])

  const handleSubmit = async (event) => {
    event.preventDefault()
    const formData = new FormData(event.currentTarget)
    if (isSignup && formData.get('password') !== formData.get('password_confirm')) {
      setNoticeType('error')
      setNotice('Konfirmasi kata sandi belum sama.')
      return
    }

    if (!csrfToken) {
      setNoticeType('error')
      setNotice('Sesi belum siap. Muat ulang halaman lalu coba lagi.')
      return
    }

    const payload = Object.fromEntries(formData.entries())
    delete payload.remember
    setIsSubmitting(true)
    setNotice('')
    try {
      const response = await fetch(`/api/fossbilling-auth.php?action=${isSignup ? 'create' : 'login'}`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify(payload),
      })
      const result = await response.json()
      if (!response.ok || result.result !== true || result.error !== null) {
        const errorMessage = typeof result.error === 'string'
          ? result.error
          : result.error?.message
        throw new Error(errorMessage || 'Permintaan tidak dapat diproses. Coba lagi.')
      }

      setIsRedirecting(true)
      if (!isSignup && wantsStorage()) {
        const status = await fetch('/api/fossbilling-auth.php?action=status', { credentials: 'same-origin' })
        const statusResult = await status.json()
        await openStorageArea(statusResult.csrfToken)
      }
    } catch (error) {
      setIsRedirecting(false)
      setNoticeType('error')
      setNotice(friendlyAuthError(error.message))
    } finally {
      setIsSubmitting(false)
    }
  }

  const handleGoogle = () => {
    // Prioritaskan OAuth langsung ke backend sendiri; fallback ke extension
    // Googleauth milik FossBilling bila env Google belum dikonfigurasi.
    const url = googleAuth?.direct_url || (isSignup ? googleAuth?.signup_url : googleAuth?.login_url)
    if (!url) {
      setNoticeType('error')
      setNotice('Login dengan Google belum tersedia. Silakan masuk dengan email.')
      return
    }
    window.location.assign(url)
  }

  const handleGoogleConfirm = async () => {
    if (!csrfToken) {
      setNoticeType('error')
      setNotice('Sesi belum siap. Muat ulang halaman lalu coba lagi.')
      return
    }

    setIsConfirmingGoogle(true)
    setNotice('')
    try {
      const response = await fetch('/api/fossbilling-auth.php?action=google-bridge-confirm', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: '{}',
      })
      const result = await response.json()
      if (!response.ok || result.result !== true || result.error !== null) {
        const errorMessage = typeof result.error === 'string'
          ? result.error
          : result.error?.message
        throw new Error(errorMessage || 'Login Google tidak dapat diselesaikan. Coba lagi.')
      }

      setGooglePending(false)
      setIsRedirecting(true)
      if (!isSignup && wantsStorage()) {
        const status = await fetch('/api/fossbilling-auth.php?action=status', { credentials: 'same-origin' })
        const statusResult = await status.json()
        await openStorageArea(statusResult.csrfToken)
      }
    } catch (error) {
      setNoticeType('error')
      setNotice(friendlyAuthError(error.message))
    } finally {
      setIsConfirmingGoogle(false)
    }
  }

  if (isRedirecting) {
    return (
      <main className="auth-loading-screen" role="status" aria-live="polite">
        <div className="auth-loading-card">
          <span className="auth-loading-mark"><img
     src="/images/logo-sc.svg"
     alt="Sangatta Cloud"
     className="h-[40px] w-[40px] object-contain"
   /></span>
          <span className="auth-loading-spinner"><LoaderCircle size={23} /></span>
          <span className="auth-card-kicker">{isSignup ? 'AKUN BERHASIL DIBUAT' : 'BERHASIL MASUK'}</span>
          <h1>{isSignup ? 'Selamat datang!' : 'Senang melihatmu kembali.'}</h1>
          <p>{wantsStorage() ? 'Membuka Storage Area...' : 'Menyiapkan dashboard pribadimu...'}</p>
          <div className="auth-loading-progress"><span /></div>
        </div>
      </main>
    )
  }

  return (
    <main className="auth-page">
      <div className="auth-atmosphere auth-atmosphere-one" />
      <div className="auth-atmosphere auth-atmosphere-two" />
      <a className="auth-back-home" href="/id">
        <ArrowLeft size={16} />
        Kembali ke beranda
      </a>

      <div className="auth-layout">
        <section className="auth-story" aria-label="Tentang Sangatta Cloud">
          <a className="auth-brand" href="/id">
            <span className="auth-brand-mark"><img
     src="/images/logo-sc.svg"
     alt="Sangatta Cloud"
     className="h-[34px] w-[34px] object-contain"
   /></span>
            <span>Sangatta <b>Cloud</b><i>.</i></span>
          </a>

          <div className="auth-story-copy">
            <span className="auth-eyebrow"><Sparkles size={14} /> CLOUD YANG LEBIH PERSONAL</span>
            <h1>{isSignup ? 'Mulai ruang digital yang terasa milikmu.' : 'Selamat datang kembali di cloud-mu.'}</h1>
            <p>
              Simpan, bagikan, dan kelola semuanya di satu tempat yang dirancang
              untuk membuat aktivitas digital terasa lebih tenang.
            </p>
          </div>

          <div className="auth-art" aria-hidden="true">
            <div className="auth-art-orbit auth-art-orbit-one" />
            <div className="auth-art-orbit auth-art-orbit-two" />
            <div className="auth-server auth-server-back"><span /><span /><span /></div>
            <div className="auth-server auth-server-front"><span /><span /><span /></div>
            <div className="auth-art-shield"><ShieldCheck size={39} strokeWidth={1.5} /></div>
            <div className="auth-art-lock"><LockKeyhole size={17} /></div>
            <div className="auth-art-glint auth-art-glint-one">✳</div>
            <div className="auth-art-glint auth-art-glint-two">✦</div>
          </div>

          <div className="auth-trust">
            <span className="auth-trust-icon"><Check size={14} /></span>
            <span>Privasi sejak awal, tanpa iklan dan pelacakan.</span>
          </div>
        </section>

        <section className="auth-card-wrap">
          <div className="auth-card">
            <div className="auth-card-heading">
              <span className="auth-mobile-mark"><Cloud size={20} /></span>
              <span className="auth-card-kicker">{isSignup ? 'BUAT AKUN' : 'AKUN SANGATTA CLOUD'}</span>
              <h2>{isSignup ? 'Buat akun baru' : 'Masuk ke akunmu'}</h2>
              <p>
                {isSignup
                  ? 'Satu langkah lagi menuju ruang digital milikmu.'
                  : 'Masuk untuk melanjutkan ke ruang digitalmu.'}
              </p>
            </div>

            <form className="auth-form" onSubmit={handleSubmit}>
              {isSignup && (
                <div className="auth-name-fields">
                  <label className="auth-field">
                    <span>Nama depan <b>*</b></span>
                    <input autoComplete="given-name" name="first_name" placeholder="Nama depan" required />
                  </label>
                  <label className="auth-field">
                    <span>Nama belakang</span>
                    <input autoComplete="family-name" name="last_name" placeholder="Nama belakang" />
                  </label>
                </div>
              )}

              <label className="auth-field">
                <span>Alamat email <b>*</b></span>
                <span className="auth-input-wrap">
                  <Mail size={17} />
                  <input
                    autoComplete="email"
                    name="email"
                    type="email"
                    placeholder="nama@email.com"
                    required
                  />
                </span>
              </label>

              {isSignup && (
                <>
                  <div className="auth-name-fields">
                    <label className="auth-field">
                      <span>Kode negara</span>
                      <select name="phone_cc" defaultValue="62" autoComplete="tel-country-code">
                        {phoneCountryCodes.map(([code, label]) => (
                          <option key={code} value={code}>{label}</option>
                        ))}
                      </select>
                    </label>
                    <label className="auth-field">
                      <span>Nomor telepon</span>
                      <input
                        autoComplete="tel-national"
                        inputMode="tel"
                        name="phone"
                        type="tel"
                        placeholder="81234567890"
                      />
                    </label>
                  </div>
                  <label className="auth-field">
                    <span>Mata uang <b>*</b></span>
                    <select name="currency" defaultValue="IDR">
                      <option value="IDR">IDR — Rupiah Indonesia</option>
                      <option value="USD">USD — US Dollar</option>
                    </select>
                  </label>
                </>
              )}

              <label className="auth-field">
                <span>Kata sandi <b>*</b></span>
                <span className="auth-input-wrap">
                  <LockKeyhole size={17} />
                  <input
                    autoComplete={isSignup ? 'new-password' : 'current-password'}
                    minLength={isSignup ? 8 : undefined}
                    name="password"
                    type={showPassword ? 'text' : 'password'}
                    placeholder={isSignup ? 'Minimal 8 karakter' : 'Masukkan kata sandi'}
                    required
                  />
                  <button
                    className="auth-password-toggle"
                    type="button"
                    onClick={() => setShowPassword((visible) => !visible)}
                    aria-label={showPassword ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'}
                  >
                    {showPassword ? <EyeOff size={16} /> : <Eye size={16} />}
                  </button>
                </span>
              </label>

              {isSignup ? (
                <label className="auth-field">
                  <span>Konfirmasi kata sandi <b>*</b></span>
                  <span className="auth-input-wrap">
                    <LockKeyhole size={17} />
                    <input
                      autoComplete="new-password"
                      minLength={8}
                      name="password_confirm"
                      type={showPassword ? 'text' : 'password'}
                      placeholder="Ulangi kata sandi"
                      required
                    />
                  </span>
                </label>
              ) : (
                <div className="auth-form-meta">
                  <label className="auth-checkbox"><input type="checkbox" name="remember" /> Ingat saya</label>
                  <a href="#forgot-password" onClick={(event) => {
                    event.preventDefault()
                    setNotice('Pemulihan kata sandi belum tersedia karena API belum dihubungkan.')
                  }}>Lupa kata sandi?</a>
                </div>
              )}

              <button className="auth-primary-button" type="submit" disabled={!csrfToken || isSubmitting}>
                {isSubmitting ? 'Memproses...' : isSignup ? 'Buat akun' : 'Masuk'}
                {!isSubmitting && <ArrowRight size={17} />}
              </button>
            </form>

            <div className="auth-divider"><span>atau lanjutkan dengan</span></div>
            {googlePending && (
              <button className="auth-google-button" type="button" onClick={handleGoogleConfirm} disabled={isConfirmingGoogle || !csrfToken}>
                <GoogleMark />
                {isConfirmingGoogle ? 'Memproses...' : 'Selesaikan login dengan Google'}
              </button>
            )}
            <button className="auth-google-button" type="button" onClick={handleGoogle} disabled={isConfirmingGoogle}>
              <GoogleMark />
              {isSignup ? 'Daftar dengan Google' : 'Lanjutkan dengan Google'}
            </button>

            {notice && (
              <p className={`auth-notice ${noticeType === 'success' ? 'auth-notice-success' : ''}`} role="status">
                {notice}
              </p>
            )}

            <p className="auth-switch">
              {isSignup ? 'Sudah punya akun?' : 'Belum punya akun?'}
              {' '}
              <a href={isSignup ? '/login' : '/signup'}>
                {isSignup ? 'Masuk' : 'Buat akun'}
              </a>
            </p>
            <p className="auth-legal">
              Dengan melanjutkan, kamu menyetujui <a href="/id/terms">Ketentuan Layanan</a>
              {' '}dan <a href="/id/privacy">Kebijakan Privasi</a>.
            </p>
          </div>
          <p className="auth-footer-note">SANGATTA CLOUD <span>·</span> RUANG DIGITAL MILIKMU</p>
        </section>
      </div>
    </main>
  )
}

export default AuthPage
