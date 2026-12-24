import { describe, expect, it } from 'vitest'
import { Moon, Sun } from 'lucide-react'
import { weatherLook, weatherScene } from './weather'

describe('weatherLook', () => {
  it('names the weather and tells day from night', () => {
    expect(weatherLook('clearsky_day').icon).toBe(Sun)
    expect(weatherLook('clearsky_night').icon).toBe(Moon)
    expect(['lightrain', 'rainshowers_day', 'heavyrain', 'heavyrainandthunder', 'partlycloudy_night', 'cloudy', 'fog'].map((s) => weatherLook(s).label))
      .toEqual(['Hujan ringan', 'Hujan', 'Hujan lebat', 'Hujan petir', 'Berawan sebagian', 'Berawan', 'Berkabut'])
  })
})

it('weatherScene: the sky for the symbol; without _day / _night the hour tells', () => {
  const noon = new Date(2026, 11, 23, 12), late = new Date(2026, 11, 23, 21)
  expect(['clearsky_day', 'fair_day', 'cloudy', 'fog', 'lightrainshowers_day', 'heavyrainandthunder', 'sleet'].map((s) => weatherScene(s, noon).kind))
    .toEqual(['clear', 'partly', 'cloudy', 'fog', 'rain', 'storm', 'snow'])
  expect([weatherScene('rain', noon).night, weatherScene('rain', late).night, weatherScene('clearsky_day', late).night, weatherScene('clearsky_night', noon).night]).toEqual([false, true, false, true])
  expect(weatherScene('heavyrain', noon).heavy).toBe(true)
})
