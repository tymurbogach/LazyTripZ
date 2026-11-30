import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { NoopAnimationsModule } from '@angular/platform-browser/animations';

import { RegisterComponent } from './register.component';
import { DialogService } from '../../../services/dialog.service';
import { controlesSinNombre } from '../../../testing/accessible-name';

// El diálogo solo muestra errores: nunca bloquea un flujo de éxito.
const dialogoStub = {
  success: () => undefined,
  error: () => undefined,
  fatalError: () => undefined,
  info: () => undefined,
  confirm: () => Promise.resolve(false),
};

describe('RegisterComponent accesibilidad', () => {
  let fixture: ComponentFixture<RegisterComponent>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [RegisterComponent, NoopAnimationsModule],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: DialogService, useValue: dialogoStub },
      ],
    }).compileComponents();
    fixture = TestBed.createComponent(RegisterComponent);
    fixture.detectChanges();
    await fixture.whenStable();
  });

  it('no deja controles sin nombre accesible', () => {
    const sinNombre = controlesSinNombre(fixture.nativeElement as Element);
    expect(sinNombre).toEqual([]);
  });
});
