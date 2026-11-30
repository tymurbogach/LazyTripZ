import { Component, Input, OnChanges, OnInit, SimpleChanges } from '@angular/core';
import { WeatherType } from '../../../../../../enum/weather.enum';

import { WeatherIconService } from '../../../../../../services/weather-icon.service';
import { MatIconModule } from '@angular/material/icon';

@Component({
  selector: 'app-details-weather-location-hour',
  standalone: true,
  imports: [MatIconModule],
  templateUrl: './details-weather-location-hour.component.html',
  styleUrl: './details-weather-location-hour.component.css'
})
export class DetailsWeatherLocationHourComponent implements OnInit, OnChanges {
  @Input() time?: string = '00:00';
  @Input() forecast?: string;
  @Input() temperature?: number = 15;
  @Input() chanceOfRain?: number = 0;

  // Clase de la fuente weather-icons para el pronóstico actual.
  iconClass: WeatherType = WeatherType.cloudy;
  // Descripción en español para el nombre accesible del icono.
  weatherDescription = 'Nublado';

  constructor(private weatherIconService: WeatherIconService) {}

  ngOnInit() {
    this.setWeatherIcon();
  }

  ngOnChanges(changes: SimpleChanges): void {
    if (changes['forecast']) {
      this.setWeatherIcon();
    }
  }

  private setWeatherIcon(): void {
    const current = this.forecast || '';
    this.iconClass = this.weatherIconService.getWeatherIconClass(current);
    this.weatherDescription = this.weatherIconService.getWeatherDescription(current);
  }
}
