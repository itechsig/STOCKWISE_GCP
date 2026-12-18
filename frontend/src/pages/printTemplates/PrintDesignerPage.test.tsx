import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { Route, Routes } from 'react-router-dom'
import { api } from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { PrintDesignerPage } from './PrintDesignerPage'
import type { Layout } from '@/features/printTemplates/api'

vi.mock('@/lib/api', async (original) => ({
  ...(await original<typeof import('@/lib/api')>()),
  api: { get: vi.fn(), put: vi.fn(), post: vi.fn() },
}))

const get = vi.mocked(api.get)
const put = vi.mocked(api.put)

const layout: Layout = {
  page: { size: 'A4', orientation: 'portrait', width: 210, height: 297 },
  elements: [{ id: 'e1', type: 'text', x: 10, y: 10, w: 80, h: 6, text: 'No {{number}}', size: 9, font: 'Arial', color: '#111111', bold: false, italic: false, underline: false, align: 'left', valign: 'top', border: false, fill: null, show: 'all' }],
}

const catalog = {
  types: [{ key: 'TRANSFER', label: 'Stock Transfer', title: 'PEMINDAHAN BARANG', fields: {
    groups: [
      { key: '', label: 'Dokumen', fields: [{ key: 'number', label: 'No. transfer', type: 'text' }, { key: 'date', label: 'Tanggal', type: 'date' }] },
      { key: 'creator', label: 'Dibuat oleh', fields: [{ key: 'creator.name', label: 'Nama', type: 'text' }, { key: 'creator.signature', label: 'Tanda tangan', type: 'image' }] },
    ],
    lines: [
      { key: 'line', label: 'Baris barang', fields: [{ key: 'no', label: 'No.', type: 'number' }, { key: 'item_code', label: 'Kode barang', type: 'text' }, { key: 'qty', label: 'Kts', type: 'number' }] },
      { key: 'item', label: 'Barang (master)', fields: [{ key: 'item.category', label: 'Kategori', type: 'text' }] },
    ],
  } }],
  functions: [{ name: 'terbilang', args: 'angka', description: 'Angka jadi kata', example: 'total | terbilang' }],
  roles: [{ slug: 'direktur', name: 'Direktur' }], fonts: ['Arial'], papers: { A3: [297, 420], A4: [210, 297], A5: [148, 210] },
}

describe('PrintDesignerPage', () => {
  beforeEach(() => {
    put.mockReset()
    get.mockImplementation(async (url: string) => {
      if (url === '/api/print-templates/catalog') return { data: { data: catalog } } as never
      if (url === '/api/print-templates/7') return { data: { data: { id: 7, name: 'Transfer A4', doc_type: 'TRANSFER', paper: 'A4 portrait', is_default: true, is_active: true, roles: [], updated_at: null, updated_by: null, layout } } } as never
      return { data: { data: [] } } as never
    })
    put.mockImplementation(async (_url, body) => ({ data: { data: { id: 7, name: (body as { name: string }).name, doc_type: 'TRANSFER', paper: 'A4 portrait', is_default: true, is_active: true, roles: [], updated_at: null, updated_by: null, layout: (body as { layout: Layout }).layout } } }) as never)
  })

  it('shows fields by name, adds elements and saves the layout', async () => {
    renderWithProviders(<Routes><Route path="/settings/print-designs/:id" element={<PrintDesignerPage />} /></Routes>, { route: '/settings/print-designs/7' })
    expect(await screen.findByText('No [No. transfer]')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Save/ })).toBeDisabled()

    fireEvent.click(screen.getByRole('button', { name: /Item table/ }))
    expect(screen.getByRole('button', { name: /Item table/ })).toBeDisabled() // one table per design
    fireEvent.click(screen.getAllByTitle('Add the value')[1]) // {{date}}
    expect(screen.getByText('[Tanggal]')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: /Save/ }))
    await waitFor(() => expect(put).toHaveBeenCalled())
    const body = put.mock.calls[0][1] as { layout: Layout }
    expect(body.layout.elements.map((e) => e.type)).toEqual(['text', 'table', 'text'])
    expect(body.layout.elements[2]).toMatchObject({ type: 'text', text: '{{date}}' })
  })

  it('opens a feature to reach its columns and puts a formula at the cursor', async () => {
    renderWithProviders(<Routes><Route path="/settings/print-designs/:id" element={<PrintDesignerPage />} /></Routes>, { route: '/settings/print-designs/7' })
    fireEvent.pointerDown(await screen.findByText('No [No. transfer]'))
    fireEvent.click(screen.getByRole('button', { name: /Dibuat oleh/ }))
    expect(screen.getByTitle('Add as image')).toBeInTheDocument() // the signature is a picture

    const text = screen.getByDisplayValue('No {{number}}') as HTMLTextAreaElement
    fireEvent.focus(text)
    text.setSelectionRange(text.value.length, text.value.length)
    fireEvent.click(screen.getAllByTitle('Add the value')[2]) // creator.name
    expect(text.value).toBe('No {{number}}{{creator.name}}')

    fireEvent.click(screen.getByRole('button', { name: 'Formulas' }))
    fireEvent.click(screen.getByTitle('Insert the example'))
    expect(text.value).toBe('No {{number}}{{creator.name}}{{total | terbilang}}')
  })

  it('makes a free table with its own rows and cells, and rows after the items', async () => {
    renderWithProviders(<Routes><Route path="/settings/print-designs/:id" element={<PrintDesignerPage />} /></Routes>, { route: '/settings/print-designs/7' })
    await screen.findByText('No [No. transfer]')
    fireEvent.click(screen.getByRole('button', { name: /Free table/ }))
    fireEvent.change(screen.getByPlaceholderText('Text, {{field}} or {{formula}}'), { target: { value: 'Gudang' } })
    fireEvent.click(screen.getByRole('button', { name: 'Merge right' }))
    fireEvent.click(screen.getByRole('button', { name: '+ Row below' }))
    expect(screen.getByText('Gudang')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: /Item table/ }))
    fireEvent.click(screen.getByRole('button', { name: '+ Add row' }))
    fireEvent.change(screen.getAllByPlaceholderText('text / {{formula}}')[0], { target: { value: 'Subtotal' } })

    fireEvent.click(screen.getByRole('button', { name: /Save/ }))
    await waitFor(() => expect(put).toHaveBeenCalled())
    const els = (put.mock.calls[0][1] as { layout: Layout }).layout.elements
    const grid = els.find((e) => e.type === 'grid')!
    expect(grid).toMatchObject({ cols: [30, 70], h: 24 })
    if (grid.type === 'grid') {
      expect(grid.rows).toHaveLength(4)
      expect(grid.rows[0].cells[0]).toMatchObject({ text: 'Gudang', span: 2 })
    }
    const table = els.find((e) => e.type === 'table')!
    if (table.type === 'table') expect(table.extraRows?.[0].cells[0].text).toBe('Subtotal')
  })
})
