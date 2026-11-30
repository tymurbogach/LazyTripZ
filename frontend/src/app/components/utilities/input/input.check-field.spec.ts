import { ComponentFixture, TestBed } from '@angular/core/testing';
import { FormControl, FormGroup, Validators } from '@angular/forms';
import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { NoopAnimationsModule } from '@angular/platform-browser/animations';

import { InputComponent } from './input.component';

// La disponibilidad solo se comprueba en el registro y al salir del campo:
// escribir un usuario de 12 caracteres dispara una sola petición y en el
// acceso no se pide nada.
describe('InputComponent comprobación de disponibilidad', () => {
  let fixture: ComponentFixture<InputComponent>;
  let httpMock: HttpTestingController;
  let campo: HTMLInputElement;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [InputComponent, NoopAnimationsModule],
      providers: [provideHttpClient(), provideHttpClientTesting()],
    }).compileComponents();

    fixture = TestBed.createComponent(InputComponent);
    const form = new FormGroup({
      username: new FormControl('', [
        Validators.required,
        Validators.minLength(3),
      ]),
    });
    fixture.componentInstance.label = 'Usuario';
    fixture.componentInstance.name = 'username';
    fixture.componentInstance.checkAvailability = true;
    fixture.componentInstance.formGroup = form;
    fixture.componentInstance.formControl = form.get(
      'username',
    ) as FormControl;
    fixture.detectChanges();

    httpMock = TestBed.inject(HttpTestingController);
    campo = fixture.nativeElement.querySelector('input') as HTMLInputElement;
  });

  afterEach(() => {
    httpMock.verify();
  });

  it('no pide disponibilidad mientras se escribe (12 teclas, 0 peticiones)', () => {
    const usuario = 'abcdefghijkl';
    expect(usuario.length).toBe(12);
    for (const letra of usuario) {
      campo.value += letra;
      campo.dispatchEvent(new Event('input'));
      fixture.detectChanges();
    }
    httpMock.expectNone('/api/auth/check/username');
  });

  it('pide disponibilidad una sola vez al salir del campo', () => {
    campo.value = 'abcdefghijkl';
    campo.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    campo.dispatchEvent(new Event('blur'));
    fixture.detectChanges();

    // Una sola petición con el valor completo: el throttle (20/min)
    // no puede responder 429 por escribir el nombre.
    const peticion = httpMock.expectOne(
      '/api/auth/check/username',
    );
    expect(peticion.request.method).toBe('POST');
    expect(peticion.request.body).toEqual({ username: 'abcdefghijkl' });
    peticion.flush({ success: true, message: 'Usuario disponible' });
    fixture.detectChanges();

    expect(fixture.componentInstance.check).toBeTrue();
    httpMock.verify();
  });

  it('en el acceso no pide disponibilidad al salir del campo', () => {
    fixture.componentInstance.checkAvailability = false;
    fixture.detectChanges();
    campo.value = 'usuarioexistente';
    campo.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    campo.dispatchEvent(new Event('blur'));
    fixture.detectChanges();
    httpMock.expectNone('/api/auth/check/username');
  });
});
