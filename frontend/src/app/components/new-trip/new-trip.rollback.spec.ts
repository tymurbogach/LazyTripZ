import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { NoopAnimationsModule } from '@angular/platform-browser/animations';
import { Router } from '@angular/router';
import { of, throwError } from 'rxjs';

import { NewTripComponent } from './new-trip.component';
import { DialogService } from '../../services/dialog.service';
import { RecommendationService } from '../../services/recommendation.service';
import { TripService } from '../../services/trip.service';

describe('NewTripComponent rollback tras fallo en destinos', () => {
  let fixture: ComponentFixture<NewTripComponent>;
  let component: NewTripComponent;
  let tripService: jasmine.SpyObj<TripService>;
  let dialogService: jasmine.SpyObj<DialogService>;
  let router: { navigate: jasmine.Spy };

  beforeEach(async () => {
    tripService = jasmine.createSpyObj<TripService>('TripService', [
      'addTrip',
      'addPetsTrip',
      'addLocationsTrip',
      'generateWeatherForecastsTrip',
      'addActivitiesTrip',
      'generateRecommendations',
      'generatePetRecommendations',
      'deleteTrip',
    ]);
    tripService.addTrip.and.returnValue(of({ success: true, message: 'ok', data: { id: 7 } }) as never);
    // Fallo en guardar destinos: debe disparar el borrado del viaje creado.
    tripService.addLocationsTrip.and.returnValue(
      throwError(() => ({ status: 500, error: { message: 'Fallo al guardar destinos' } })) as never,
    );
    tripService.generateWeatherForecastsTrip.and.returnValue(of({ success: true, message: 'ok', data: { saved: 0, failed: [] } }) as never);
    tripService.addActivitiesTrip.and.returnValue(of({ success: true, message: 'ok' }) as never);
    tripService.generateRecommendations.and.returnValue(of({}) as never);
    tripService.generatePetRecommendations.and.returnValue(of({}) as never);
    tripService.deleteTrip.and.returnValue(of({} as never) as never);

    dialogService = jasmine.createSpyObj<DialogService>('DialogService', ['confirm', 'error', 'info', 'fatalError']);
    dialogService.confirm.and.resolveTo(true);
    dialogService.error.and.resolveTo(undefined);
    dialogService.info.and.resolveTo(undefined);

    router = { navigate: jasmine.createSpy('navigate') };

    await TestBed.configureTestingModule({
      imports: [NewTripComponent, NoopAnimationsModule],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: TripService, useValue: tripService },
        { provide: DialogService, useValue: dialogService },
        { provide: RecommendationService, useValue: { getRecommendationTypes: () => of({ success: true, data: [] }) } },
        { provide: Router, useValue: router },
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(NewTripComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
  });

  function rellenarFormularioValido(): void {
    component.form.get('name')?.setValue('Viaje de prueba');
    component.form.get('adults')?.setValue(2);
    component.form.get('children')?.setValue(0);
    component.addLocation();
    const grupo = component.locations.at(0);
    grupo.get('locality')?.setValue('Valencia');
    grupo.get('province')?.setValue('Valencia');
    grupo.get('country')?.setValue('España');
    grupo.get('start_date')?.setValue('2026-06-01');
    grupo.get('end_date')?.setValue('2026-06-05');
    fixture.detectChanges();
    expect(component.form.valid).toBeTrue();
  }

  it('borra el viaje creado si falla guardar destinos y avisa en español', async () => {
    rellenarFormularioValido();

    component.onSubmit();
    // La confirmación y las peticiones encadenadas son promesas/microtareas.
    for (let i = 0; i < 10; i++) {
      await new Promise((resolve) => setTimeout(resolve, 0));
      await fixture.whenStable();
    }
    fixture.detectChanges();

    expect(tripService.addTrip).toHaveBeenCalled();
    expect(tripService.addLocationsTrip).toHaveBeenCalled();
    expect(tripService.deleteTrip).toHaveBeenCalledWith(7);
    expect(router.navigate).not.toHaveBeenCalled();
    expect(dialogService.error).toHaveBeenCalled();
    const mensaje = (dialogService.error.calls.mostRecent().args[0] ?? '') as string;
    expect(mensaje.length).toBeGreaterThan(0);
    // Sin inglés visible en el aviso del wizard.
    expect(mensaje.toLowerCase()).not.toContain('too many attempts');
    expect(component.isSubmitting).toBeFalse();
  });
});
