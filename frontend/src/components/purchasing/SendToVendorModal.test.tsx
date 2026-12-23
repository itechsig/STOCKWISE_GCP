import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { api } from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { SendToVendorModal } from './SendToVendorModal'

const share = {
  vendors: [{ id: 5, name: 'PT Maju', email: 'sales@maju.co.id', phone: '081234567890' }], subject: 'PO', message: 'Yth. PT Maju,\nPO',
  pdf_url: 'https://x/po.pdf', link_days: 7, mail_ready: false, public_base: 'https://x',
}

describe('Send PO', () => {
  beforeEach(() => {
    localStorage.setItem('stockwise_token', 't')
    vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve({ data: url.endsWith('/vendor-share') ? { data: share } : { user: { id: 1, name: 'Budi', roles: [], permissions: [] }, data: [] } }) as never)
  })
  afterEach(() => { vi.restoreAllMocks(); localStorage.clear() })

  it('offers WhatsApp, email and the upload of the proof', async () => {
    renderWithProviders(<SendToVendorModal poId={9} number="PO/1" onClose={() => {}} />)
    const tabs = await screen.findByRole('tablist', { name: 'Send by' })
    expect(within(tabs).getAllByRole('tab').map((t) => t.textContent)).toEqual(['WhatsApp', 'Email', 'Upload proof'])
    const to = await screen.findByLabelText(/Vendor WhatsApp number/)
    await waitFor(() => expect(to).toHaveValue('081234567890'))
    // no email account on the server: said, and not sent
    await userEvent.click(within(tabs).getByRole('tab', { name: 'Email' }))
    expect(screen.getByRole('button', { name: 'Send email' })).toBeDisabled()
  })

  it('uploads the proof, then closes', async () => {
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { data: {} } } as never)
    const onClose = vi.fn()
    renderWithProviders(<SendToVendorModal poId={9} number="PO/1" proofName="lama.pdf" onClose={onClose} />)
    await userEvent.click(await screen.findByRole('tab', { name: 'Upload proof' }))
    expect(screen.getByText(/lama\.pdf/)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Upload proof' }))
    expect(document.querySelector('[data-field=stv-proof]')).toHaveAttribute('aria-invalid', 'true')
    expect(post).not.toHaveBeenCalled()

    const file = new File(['x'], 'nota.pdf', { type: 'application/pdf' })
    await userEvent.upload(screen.getByLabelText('Purchase proof'), file)
    await userEvent.click(screen.getByRole('button', { name: 'Upload proof' }))
    await waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(post.mock.calls[0][0]).toBe('/api/purchase-orders/9/proof')
    expect((post.mock.calls[0][1] as FormData).get('file')).toBe(file)
  })
})
