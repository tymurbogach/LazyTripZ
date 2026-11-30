import { ChangeDetectionStrategy, Component, Input } from '@angular/core';
import { CommonModule } from '@angular/common';
import { WeatherForecastDay } from '../../../../../interfaces/response.interface';
import { WeatherType } from '../../../../../enum/weather.enum';
import { WeatherIconService } from '../../../../../services/weather-icon.service';
import { MatIconModule } from '@angular/material/icon';

@Component({
  selector: 'app-details-weather-location-day',
  imports: [CommonModule, MatIconModule],
  templateUrl: './details-weather-location-day.component.html',
  styleUrl: './details-weather-location-day.component.css',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DetailsWeatherLocationDayComponent {
  @Input() weatherForecast?: WeatherForecastDay;

  // Clase de la fuente weather-icons para el pronóstico del día.
  iconClass: WeatherType = WeatherType.cloudy;
  // Descripción en español para el nombre accesible del icono.
  weatherDescription = 'Nublado';

  constructor(private weatherIconService: WeatherIconService) {}

    ngOnInit() {
      this.setWeatherIcon();
    }

  private setWeatherIcon(): void {
    const current = this.weatherForecast?.forecast || '';
    this.iconClass = this.weatherIconService.getWeatherIconClass(current);
    this.weatherDescription = this.weatherIconService.getWeatherDescription(current);
  }
}
