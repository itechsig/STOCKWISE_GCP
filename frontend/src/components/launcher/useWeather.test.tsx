import { screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { api } from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { useWeather } from './weather'

function Show() { const w = useWeather(); return <p>{w ? `${w.symbol} ${w.temperature}` : 'none'}</p> }
beforeEach(() => localStorage.clear())
afterEach(() => { vi.restoreAllMocks(); vi.unstubAllGlobals(); localStorage.clear() })

it('shows the office weather while the browser still asks for the location', async () => {
  vi.stubGlobal('isSecureContext', true)
  vi.stubGlobal('navigator', Object.assign(Object.create(navigator), { geolocation: { getCurrentPosition: vi.fn() } }))
  vi.spyOn(api, 'get').mockResolvedValue({ data: { data: { symbol: 'rain', temperature: 29, place: 'Sidoarjo' } } })
  renderWithProviders(<Show />)
  expect(await screen.findByText('rain 29')).toBeInTheDocument()
})

it('keeps the last weather when there is no answer, not one of long ago', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: null } })
  const keep = (hours: number) => localStorage.setItem('stockwise_weather', JSON.stringify({ at: Date.now() - hours * 3_600_000, weather: { symbol: 'cloudy', temperature: 27, place: null } }))
  keep(1)
  const first = renderWithProviders(<Show />)
  await waitFor(() => expect(get).toHaveBeenCalled())
  expect(screen.getByText('cloudy 27')).toBeInTheDocument()
  first.unmount()
  keep(5)
  renderWithProviders(<Show />)
  expect(screen.getByText('none')).toBeInTheDocument()
})
