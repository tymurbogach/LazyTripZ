import { Component } from '@angular/core';
import { RouterModule } from '@angular/router';
import { trigger, transition, style, animate } from '@angular/animations';

@Component({
  selector: 'app-auth',
  imports: [RouterModule],
  templateUrl: './auth.component.html',
  styleUrl: './auth.component.css',
  animations: [
    trigger('fadeInOut', [
      transition(':enter', [
        style({ opacity: 0, transform: 'translateY(-50px)'}),
        animate('0.5s ease-in-out', style({ opacity: 1, transform: 'translateY(0px)'}))
      ]),
    ])
  ]
})
export class AuthComponent {}
