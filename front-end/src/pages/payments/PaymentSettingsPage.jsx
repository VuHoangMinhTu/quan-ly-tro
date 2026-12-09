import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { getApiErrorMessage } from '../../api/getApiErrorMessage'
import { getPaymentProfile, savePaymentProfile, syncUnpaidInvoices } from '../../api/paymentSettingsApi'
import PrivatePaymentQr, { LocalQrImage } from '../../components/payments/PrivatePaymentQr'

const fieldClass = 'mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 py-2'

export default function PaymentSettingsPage() {
  const cache = useQueryClient()
  const ownerId = String(cache.getQueryData(['me'])?.data?.data?.landlord?.id ?? '')
  const profileKey = ['landlord', ownerId, 'payment-profile']
  const profileQuery = useQuery({ queryKey: profileKey, queryFn: getPaymentProfile })
  const [profile, setProfile] = useState(null)
  const [qrFile, setQrFile] = useState(null)
  const [removeQr, setRemoveQr] = useState(false)
  const [uploadError, setUploadError] = useState('')
  const [confirmInvoiceSync, setConfirmInvoiceSync] = useState(false)
  const shownProfile = profile ?? profileQuery.data?.data?.data ?? { bank_name: '', bank_account_name: '', bank_account_number: '' }
  const [notice, setNotice] = useState('')
  const profileMutation = useMutation({ mutationFn: savePaymentProfile, onSuccess: response => {
    cache.setQueryData(profileKey, response)
    cache.invalidateQueries({ queryKey: ['invoice'] })
    setProfile(null); setQrFile(null); setRemoveQr(false); setUploadError(''); setNotice('Đã lưu thông tin nhận thanh toán.')
  } })
  const invoiceSyncMutation = useMutation({ mutationFn: syncUnpaidInvoices, onSuccess: response => {
    cache.invalidateQueries({ queryKey: ['invoice'] })
    setConfirmInvoiceSync(false)
    setNotice(response?.data?.message || 'Đã kiểm tra hóa đơn chưa thanh toán.')
  } })
  const error = profileQuery.error || profileMutation.error || invoiceSyncMutation.error
  const submitProfile = event => {
    event.preventDefault()
    if (profileQuery.isPending || profileQuery.isError || uploadError) return
    const data = new FormData()
    for (const field of ['bank_name', 'bank_account_name', 'bank_account_number']) data.set(field, shownProfile[field] ?? '')
    if (qrFile) data.set('payment_qr', qrFile)
    if (removeQr) data.set('remove_payment_qr', '1')
    setNotice('')
    profileMutation.mutate(data)
  }

  return <section className="mx-auto max-w-3xl space-y-5">
    <h2 className="text-2xl font-bold">Cài đặt thanh toán</h2>
    {notice && <p role="status" className="rounded-lg bg-green-50 p-3 text-sm text-green-800">{notice}</p>}
    {error && <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-700">{getApiErrorMessage(error)}</p>}
    <form onSubmit={submitProfile} className="space-y-4 rounded-xl bg-white p-4 shadow-sm sm:p-6">
      <div><h3 className="text-lg font-semibold">Thông tin nhận thanh toán</h3><p className="text-sm text-slate-600">Tài khoản ngân hàng và QR chuyển khoản thủ công của bạn.</p></div>
      {!profileQuery.isPending && !shownProfile.bank_name && !shownProfile.bank_account_name && !shownProfile.bank_account_number && !shownProfile.has_payment_qr && <p className="text-sm text-slate-500">Chưa thiết lập thông tin nhận thanh toán.</p>}
      {[["bank_name", "Ngân hàng"], ["bank_account_name", "Tên chủ tài khoản"], ["bank_account_number", "Số tài khoản"]].map(([key, label]) => <label key={key} className="block text-sm font-medium">{label}<input disabled={profileQuery.isPending || profileMutation.isPending} className={fieldClass} value={shownProfile[key] ?? ''} onChange={(event) => setProfile({ ...shownProfile, [key]: event.target.value })} autoComplete="off" /></label>)}
      <div className="space-y-3"><h4 className="text-sm font-medium">QR thanh toán</h4>
        {qrFile ? <LocalQrImage key={`${qrFile.name}-${qrFile.lastModified}`} blob={qrFile} alt="QR mới đã chọn" className="h-48 w-48 max-w-full rounded-lg border bg-white p-2 object-contain" /> : !removeQr && shownProfile.has_payment_qr && <PrivatePaymentQr profile={shownProfile} className="h-48 w-48 max-w-full rounded-lg border bg-white p-2 object-contain" />}
        <div className="flex flex-wrap items-center gap-3"><label className="inline-flex min-h-11 cursor-pointer items-center rounded-lg border px-4 text-sm">{qrFile || shownProfile.has_payment_qr ? 'Thay ảnh QR' : 'Upload ảnh QR'}<input type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" disabled={profileQuery.isPending || profileMutation.isPending} onChange={event => {
          const file = event.target.files?.[0]
          event.target.value = ''
          if (!file) return
          if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type) || file.size > 5 * 1024 * 1024) { setUploadError('Vui lòng chọn ảnh PNG, JPG hoặc WebP, tối đa 5 MB.'); return }
          setUploadError(''); setQrFile(file); setRemoveQr(false)
        }} /></label>{(qrFile || (shownProfile.has_payment_qr && !removeQr)) && <button type="button" disabled={profileMutation.isPending} onClick={() => { setQrFile(null); setRemoveQr(true); setUploadError('') }} className="min-h-11 rounded-lg border border-red-200 px-4 text-sm text-red-700">Xóa QR</button>}</div>
        <p className="text-xs text-slate-500">PNG, JPG hoặc WebP, tối đa 5 MB. Thay đổi có hiệu lực sau khi lưu.</p>
        {removeQr && <p className="text-sm text-slate-600">QR sẽ được xóa khỏi cài đặt sau khi lưu. Hóa đơn đã phát hành vẫn giữ QR đã chốt.</p>}
        {uploadError && <p role="alert" className="text-sm text-red-600">{uploadError} <button type="button" onClick={() => setUploadError('')} className="min-h-11 underline">Bỏ qua ảnh này</button></p>}
      </div>
      <button disabled={profileQuery.isPending || profileQuery.isError || profileMutation.isPending || Boolean(uploadError)} className="min-h-11 rounded-lg bg-slate-900 px-4 text-white disabled:opacity-50">{profileMutation.isPending ? 'Đang lưu...' : 'Lưu thông tin'}</button>
    </form>
    <section className="space-y-3 rounded-xl border border-amber-200 bg-amber-50 p-4 sm:p-6">
      <div><h3 className="font-semibold text-slate-900">Đồng bộ hóa đơn đã phát hành</h3><p className="mt-1 text-sm text-slate-700">Hóa đơn nháp dùng thông tin thanh toán hiện tại. Hóa đơn đã phát hành giữ bản chụp lúc phát hành. Bạn có thể chủ động cập nhật các hóa đơn UNPAID chưa có giao dịch hoặc yêu cầu PayOS đang xử lý; hóa đơn đã thanh toán và hóa đơn cần đối soát sẽ được giữ nguyên.</p></div>
      <button type="button" disabled={invoiceSyncMutation.isPending} onClick={() => setConfirmInvoiceSync(true)} className="min-h-11 rounded-lg border border-amber-300 bg-white px-4 text-sm font-medium text-slate-900 disabled:opacity-50">{invoiceSyncMutation.isPending ? 'Đang cập nhật...' : 'Cập nhật hóa đơn đủ điều kiện'}</button>
    </section>
    {confirmInvoiceSync && <div role="dialog" aria-modal="true" aria-labelledby="sync-invoice-title" className="fixed inset-0 z-[100] flex items-center justify-center bg-black/50 p-4"><div className="w-full max-w-lg rounded-xl bg-white p-5 shadow-xl sm:p-6"><h3 id="sync-invoice-title" className="text-lg font-semibold">Cập nhật thông tin thanh toán?</h3><p className="mt-3 text-sm text-slate-600">Chỉ snapshot của hóa đơn UNPAID chưa có payment và không có yêu cầu PayOS đang hoạt động/đối soát mới được cập nhật. Tiền hóa đơn, khoản thu và lịch sử thanh toán không thay đổi.</p><div className="mt-5 flex flex-wrap justify-end gap-3"><button type="button" disabled={invoiceSyncMutation.isPending} onClick={() => setConfirmInvoiceSync(false)} className="min-h-11 rounded-lg border px-4">Hủy</button><button type="button" disabled={invoiceSyncMutation.isPending} onClick={() => invoiceSyncMutation.mutate()} className="min-h-11 rounded-lg bg-slate-900 px-4 text-white disabled:opacity-50">Xác nhận cập nhật</button></div></div></div>}
  </section>
}
