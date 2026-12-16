import { describe, expect, it } from 'vitest'
import { Moon, Sun } from 'lucide-react'
import { weatherLook } from './weather'

describe('weatherLook', () => {
  it('names the weather and tells day from night', () => {
    expect(weatherLook('clearsky_day').icon).toBe(Sun)
    expect(weatherLook('clearsky_night').icon).toBe(Moon)
    expect(['lightrain', 'rainshowers_day', 'heavyrain', 'heavyrainandthunder', 'partlycloudy_night', 'cloudy', 'fog'].map((s) => weatherLook(s).label))
      .toEqual(['Hujan ringan', 'Hujan', 'Hujan lebat', 'Hujan petir', 'Berawan sebagian', 'Berawan', 'Berkabut'])
  })
})
