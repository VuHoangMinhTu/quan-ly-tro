import AuthLayout from '../../components/ui/AuthLayout'
import { getApiErrorMessage } from '../../api/getApiErrorMessage'
import { useEffect, useRef, useState } from 'react'
import { completeLogin } from '../../api/authSession'
import { getSession, isCurrentSession } from '../../api/session'
import { Link, useLocation, useNavigate } from 'react-router-dom'
import { exchangeGoogleCode } from '../../api/authApi'

export default function GoogleCallbackPage() {
  const { hash } = useLocation()
  const navigate = useNavigate()
  const code = new URLSearchParams(hash.slice(1)).get('code')
  const [error, setError] = useState('')
  const loginPromise = useRef(null)

  useEffect(() => {
    if (!code) {
      return
    }

    let active = true

    if (!loginPromise.current) {
      loginPromise.current = (async () => {
        const previousSession = getSession()
        const verifier = sessionStorage.getItem('beehouse.google.verifier')
        if (!verifier) return null
        sessionStorage.removeItem('beehouse.google.verifier')
        const response = await exchangeGoogleCode(code, verifier)
        const token = response.data.data.token

        return completeLogin(token, previousSession)
      })()
    }

    const finishGoogleLogin = async () => {
      try {
        const session = await loginPromise.current

        if (active && !session) {
          setError('Luồng đăng nhập Google không còn hiệu lực. Vui lòng thử lại.')
        } else if (active && isCurrentSession(session)) {
          navigate('/dashboard', { replace: true })
        }
      } catch (requestError) {
        if (active) {
          setError(getApiErrorMessage(requestError))
        }
      }
    }

    finishGoogleLogin()

    return () => {
      active = false
    }
  }, [code, navigate])

  if (!code || error) {
    return (
      <AuthLayout>
        <section>
          <h1>Không thể đăng nhập bằng Google</h1>
          <p role="alert">{error || 'Đăng nhập Google thất bại.'}</p>
          <Link className="mt-4 inline-flex min-h-11 items-center font-medium underline sm:min-h-0" to="/login">
            Quay lại đăng nhập
          </Link>
        </section>
      </AuthLayout>
    )
  }

  return (
    <AuthLayout>
      <section role="status">
        <h1>Đang đăng nhập bằng Google…</h1>
        <p>Bạn sẽ được chuyển đến BeeHouse khi đăng nhập hoàn tất.</p>
      </section>
    </AuthLayout>
  )
}
