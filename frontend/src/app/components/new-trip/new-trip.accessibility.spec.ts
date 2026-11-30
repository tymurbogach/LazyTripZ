import { ComponentFixture, TestBed } from '@angular/core/testing';
import { FormControl } from '@angular/forms';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { NoopAnimationsModule } from '@angular/platform-browser/animations';
import { of } from 'rxjs';

import { NewTripComponent } from './new-trip.component';
import { DialogService } from '../../services/dialog.service';
import { RecommendationService } from '../../services/recommendation.service';
import { TripService } from '../../services/trip.service';
import { controlesSinNombre } from '../../testing/accessible-name';

// Tipos de ejemplo: uno general y uno de mascotas.
const tiposStub = {
  success: true,
  data: [
    { name: 'gastronomia', label: 'Gastronomía', icon: 'restaurant', category: 'general' },
    { name: 'parques', label: 'Parques', icon: 'pets', category: 'mascotas' },
  ],
};

describe('NewTripComponent accesibilidad', () => {
  let fixture: ComponentFixture<NewTripComponent>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [NewTripComponent, NoopAnimationsModule],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        {
          provide: DialogService,
          useValue: {
            success: () => undefined,
            error: () => undefined,
            fatalError: () => undefined,
            info: () => undefined,
            confirm: () => Promise.resolve(false),
          },
        },
        {
          provide: RecommendationService,
          useValue: { getRecommendationTypes: () => of(tiposStub) },
        },
        { provide: TripService, useValue: {} },
      ],
    }).compileComponents();
    fixture = TestBed.createComponent(NewTripComponent);
    fixture.detectChanges();
    await fixture.whenStable();
  });

  function sinNombreEnPaso(paso: number): string[] {
    fixture.componentInstance.currentStep = paso;
    fixture.detectChanges();
    return controlesSinNombre(fixture.nativeElement as Element);
  }

  it('paso 0 (datos) sin controles sin nombre', () => {
    expect(sinNombreEnPaso(0)).toEqual([]);
  });

  it('paso 1 (destinos) sin controles sin nombre', () => {
    // El segundo destino muestra el botón de eliminar.
    fixture.componentInstance.addLocation();
    expect(sinNombreEnPaso(1)).toEqual([]);
  });

  it('paso 2 (actividades) sin controles sin nombre', () => {
    fixture.componentInstance.addLocation();
    fixture.componentInstance.addActivity();
    expect(sinNombreEnPaso(2)).toEqual([]);
  });

  it('paso 3 (recomendaciones) sin controles sin nombre', () => {
    // Con mascota se muestra también la sección de mascotas.
    fixture.componentInstance.pets.push(new FormControl('dog'));
    expect(sinNombreEnPaso(3)).toEqual([]);
  });

  it('los selectores de transporte y mascotas publican su estado', () => {
    fixture.componentInstance.currentStep = 0;
    fixture.detectChanges();
    const raiz = fixture.nativeElement as Element;
    const transporte = Array.from(
      raiz.querySelectorAll('button[aria-pressed]'),
    ).filter((b) => b.getAttribute('aria-label')?.startsWith('Transporte:'));
    // Cuatro medios: coche, autobús, tren y avión.
    expect(transporte.length).toBe(4);
    expect(
      transporte.map((b) => b.getAttribute('aria-pressed')),
    ).toEqual(['false', 'false', 'false', 'false']);

    const coche = raiz.querySelector(
      'button[aria-label="Transporte: coche"]',
    ) as HTMLButtonElement;
    coche.click();
    fixture.detectChanges();
    expect(coche.getAttribute('aria-pressed')).toBe('true');

    const perro = raiz.querySelector('button[aria-label="Viajo con perro"]');
    expect(perro?.getAttribute('aria-pressed')).toBe('false');
  });

  it('el paso de datos muestra el "*" obligatorio fuera del nombre', () => {
    fixture.componentInstance.currentStep = 0;
    fixture.detectChanges();
    const raiz = fixture.nativeElement as Element;
    const nombre = raiz.querySelector('#trip-name') as HTMLInputElement;
    expect(nombre).toBeTruthy();
    const etiqueta = raiz.querySelector(
      'label[for="trip-name"]',
    ) as HTMLElement;
    // Visible con "*", pero el nombre accesible no lo cuenta.
    expect(etiqueta.textContent).toContain('*');
    expect(
      etiqueta.querySelector('span[aria-hidden="true"]')?.textContent,
    ).toContain('*');
    expect(controlesSinNombre(raiz)).toEqual([]);
  });
});
