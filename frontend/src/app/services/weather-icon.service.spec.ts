import { TestBed } from '@angular/core/testing';

import { WeatherType } from '../enum/weather.enum';
import { WeatherIconService } from './weather-icon.service';

// Cubre el mapeo de códigos de OpenWeatherMap a la fuente local.
describe('WeatherIconService', () => {
  let service: WeatherIconService;

  beforeEach(() => {
    TestBed.configureTestingModule({});
    service = TestBed.inject(WeatherIconService);
  });

  it('crea el servicio', () => {
    expect(service).toBeTruthy();
  });

  it('asigna el icono de sol al cielo despejado', () => {
    expect(service.getWeatherIconClass('Clear')).toBe(WeatherType.sunny);
  });

  it('asigna el icono nublado a las nubes', () => {
    expect(service.getWeatherIconClass('Clouds')).toBe(WeatherType.cloudy);
  });

  it('asigna el icono de lluvia a la lluvia', () => {
    expect(service.getWeatherIconClass('Rain')).toBe(WeatherType.rain);
  });

  it('usa el icono nublado para un código desconocido', () => {
    expect(service.getWeatherIconClass('Volcano')).toBe(WeatherType.cloudy);
  });

  it('describe el pronóstico en español', () => {
    expect(service.getWeatherDescription('Clear')).toBe('Despejado');
    expect(service.getWeatherDescription('Volcano')).toBe('Nublado');
  });
});
