// BEEHOUSE_NAV_CONTEXT_V1
import { safeReturnTo } from '../../utils/navigationContext'
import { applyApiFieldErrors, getApiErrorMessage } from '../../api/getApiErrorMessage'
import { completeLogin } from '../../api/authSession'
import { getSession, isCurrentSession } from '../../api/session'
import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Link, useLocation, useNavigate } from 'react-router-dom'
import { login } from '../../api/authApi'
import GoogleButton from '../../components/ui/GoogleButton'
import AuthLayout from '../../components/ui/AuthLayout'

const schema = z.object({
  email: z.string().min(1, 'Vui lòng nhập email').email('Email không hợp lệ'),
  password: z.string().min(1, 'Vui lòng nhập mật khẩu'),
})

export default function LoginPage() {
  const navigate = useNavigate()
  const location = useLocation()
  const form = useForm({ resolver: zodResolver(schema) })
  const [isGoogleRedirecting, setIsGoogleRedirecting] = useState(false)
  const [googleError, setGoogleError] = useState('')

  const mutation = useMutation({
    mutationFn: async (data) => {
      const previousSession = getSession()
      const response = await login(data)
      return completeLogin(response.data.data.token, previousSession)
    },
    onSuccess: session => { if (isCurrentSession(session)) navigate(safeReturnTo(location.state?.returnTo, '/dashboard'), { replace: true }) },
    onError: (error) => applyApiFieldErrors(error, form.setError),
  })

  const handleGoogleLogin = async () => {
    setGoogleError('')
    setIsGoogleRedirecting(true)
    try {
      const toHex = bytes => Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
      const verifier = toHex(crypto.getRandomValues(new Uint8Array(32)))
      const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(verifier))
      sessionStorage.setItem('beehouse.google.verifier', verifier)
      window.location.assign(`${import.meta.env.VITE_API_BASE_URL}/auth/google/redirect?challenge=${toHex(new Uint8Array(digest))}`)
    } catch {
      setGoogleError('Không thể bắt đầu đăng nhập Google. Vui lòng thử lại hoặc đăng nhập bằng mật khẩu.')
      setIsGoogleRedirecting(false)
    }
  }

  const error = mutation.error ? getApiErrorMessage(mutation.error) : ''

  return (
    <AuthLayout>
      <form onSubmit={form.handleSubmit((data) => mutation.mutate(data))}>
        <h1>Đăng nhập</h1>
        <p className="bh-auth-intro">Tiếp tục vào không gian quản lý BeeHouse của bạn.</p>

        {location.state?.message && (
          <p className="mb-3 text-sm text-green-700">{location.state.message}</p>
        )}

        {location.state?.error && !error && <p role="alert" className="mb-3 text-sm text-red-600">{location.state.error}</p>}
        {googleError && <p role="alert" className="mb-3 text-sm text-red-600">{googleError}</p>}

        <label>
          Email
          <input className="min-h-11 sm:min-h-0 mt-1 mb-1 w-full min-w-0 rounded border p-2" {...form.register('email')} />
        </label>
        <p className="mb-3 text-sm text-red-600">{form.formState.errors.email?.message}</p>

        <label>
          Mật khẩu
          <input
            type="password"
            className="min-h-11 sm:min-h-0 mt-1 mb-1 w-full min-w-0 rounded border p-2"
            {...form.register('password')}
          />
        </label>
        <p className="mb-2 text-sm text-red-600">{form.formState.errors.password?.message}</p>
        <p className="mb-4 text-right text-sm"><Link className="inline-flex min-h-11 items-center font-medium text-slate-700 underline lg:min-h-0" to="/forgot-password">Quên mật khẩu?</Link></p>

        {error && <p className="mb-3 text-sm text-red-600">{error}</p>}

        <button
          disabled={mutation.isPending}
          className="bh-auth-primary w-full"
        >
          {mutation.isPending ? 'Đang đăng nhập...' : 'Đăng nhập'}
        </button>

        <div className="my-5 flex items-center gap-3" aria-hidden="true">
          <span className="h-px flex-1 bg-slate-200" />
          <span className="text-xs font-medium text-slate-500">hoặc</span>
          <span className="h-px flex-1 bg-slate-200" />
        </div>

        <GoogleButton
          onClick={handleGoogleLogin}
          disabled={mutation.isPending}
          isLoading={isGoogleRedirecting}
        />

        <p className="mt-4 text-center text-sm">
          Chưa có tài khoản?{' '}
          <Link className="inline-flex min-h-11 items-center font-medium underline lg:min-h-0" to="/register">
            Đăng ký
          </Link>
        </p>
      </form>
    </AuthLayout>
  )
}
