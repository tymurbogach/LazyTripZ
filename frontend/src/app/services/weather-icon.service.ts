import { Injectable } from '@angular/core';
import { WeatherType } from '../enum/weather.enum';

// Convierte el código principal de OpenWeatherMap en la clase de la fuente
// weather-icons ya vendida en el proyecto (sin descargas externas).
// La descripción queda en español para el nombre accesible del icono.
@Injectable({
  providedIn: 'root',
})
export class WeatherIconService {
  getWeatherIconClass(weatherType: string): WeatherType {
    switch (weatherType?.toLowerCase()) {
      case 'clear':
        return WeatherType.sunny;
      case 'clouds':
        return WeatherType.cloudy;
      case 'rain':
      case 'drizzle':
        return WeatherType.rain;
      case 'thunderstorm':
        return WeatherType.stormShowers;
      case 'snow':
        return WeatherType.snow;
      default:
        return WeatherType.cloudy;
    }
  }

  getWeatherDescription(weatherType: string): string {
    switch (weatherType?.toLowerCase()) {
      case 'clear':
        return 'Despejado';
      case 'clouds':
        return 'Nublado';
      case 'rain':
        return 'Lluvia';
      case 'drizzle':
        return 'Llovizna';
      case 'thunderstorm':
        return 'Tormenta';
      case 'snow':
        return 'Nieve';
      default:
        return 'Nublado';
    }
  }
}
