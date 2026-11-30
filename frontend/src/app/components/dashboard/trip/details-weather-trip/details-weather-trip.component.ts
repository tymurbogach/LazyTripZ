import { Component, EventEmitter, Input, OnInit, Output } from '@angular/core';
import { RouterLink } from '@angular/router';
import { DetailsWeatherLocationDayComponent } from './details-weather-location-day/details-weather-location-day.component';
import { MatIconModule } from '@angular/material/icon';
import { TripService } from '../../../../services/trip.service';
import { DialogService } from '../../../../services/dialog.service';
import { CommonModule } from '@angular/common';

@Component({
  selector: 'app-details-weather-trip',
  imports: [RouterLink, DetailsWeatherLocationDayComponent, MatIconModule, CommonModule],
  templateUrl: './details-weather-trip.component.html',
  styleUrl: './details-weather-trip.component.css'
})
export class DetailsWeatherTripComponent implements OnInit {
  @Input() tripId?: number;
  @Input() lastUpdated?: Date;
  @Input() locations?: any[] = [];

  @Output() refresh = new EventEmitter<void>();

  public isLoading: boolean = false;

  constructor(
    private tripService: TripService,
    private dialogService: DialogService
  ) {}

  ngOnInit(): void {
    this.isLoading = false;
  }

  refreshWeatherForecast(): void {
    if (this.tripId) {
      this.isLoading = true;
      this.tripService.refreshWeatherForecastsTrip(this.tripId).subscribe({
        next: (data) => {
          // El backend avisa del fallo parcial con 200 y la lista failed.
          if (data.data.failed.length > 0) {
            this.dialogService.info(data.message ?? 'No se pudo actualizar el clima de algún destino.');
          }
          this.refresh.emit();
          this.isLoading = false;
        },
        error: (err) => {
          // El backend responde 502 con el mensaje cuando todo falla.
          this.dialogService.error(err?.error?.message ?? 'No se pudo actualizar el clima.');
          this.isLoading = false;
        }
      });
    }
  }
}
